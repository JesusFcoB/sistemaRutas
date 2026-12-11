from __future__ import annotations

import json
import os
from datetime import datetime, timezone
from typing import Any

import psycopg
from fastapi import FastAPI, HTTPException
from pydantic import BaseModel, Field

from .services.llm_client import extract_report_llm
from .services.router_client import get_candidate_routes, RouterError
from .services.scoring import score_route, explain_choice

app = FastAPI(title="Ruta Copiloto Geo/AI Service", version="0.1.0")


def get_db_url() -> str:
    url = os.getenv("DATABASE_URL")
    if url:
        return url
    # Fallback to discrete env vars (useful outside docker)
    host = os.getenv("DB_HOST", "localhost")
    port = os.getenv("DB_PORT", "5432")
    name = os.getenv("DB_DATABASE", "ruta_copiloto")
    user = os.getenv("DB_USERNAME", "postgres")
    password = os.getenv("DB_PASSWORD", "postgres")
    return f"postgresql://{user}:{password}@{host}:{port}/{name}"


class ScoreRequest(BaseModel):
    origin: tuple[float, float] = Field(..., description="(lat, lon)")
    destination: tuple[float, float] = Field(..., description="(lat, lon)")
    alternatives: int = Field(3, ge=1, le=5)
    preferences: dict[str, Any] = Field(default_factory=dict)
    # Optional: client can pass current hour context; defaults to now UTC.
    now_iso: str | None = None


class ParseRequest(BaseModel):
    text: str = Field("", description="Free-text report from user")
    lat: float | None = None
    lon: float | None = None


def _now(req_now: str | None) -> datetime:
    if req_now:
        try:
            dt = datetime.fromisoformat(req_now.replace("Z", "+00:00"))
            if dt.tzinfo is None:
                dt = dt.replace(tzinfo=timezone.utc)
            return dt
        except Exception:
            pass
    return datetime.now(timezone.utc)


def _fetch_reports_near_geometry(conn: psycopg.Connection, geojson: dict[str, Any], radius_m: int = 35) -> list[dict[str, Any]]:
    # Match active reports within radius_m of the route geometry.
    sql = """
        SELECT
            id::text,
            category,
            severity,
            confidence,
            confirmations,
            summary,
            ST_Y(geom::geometry) AS lat,
            ST_X(geom::geometry) AS lon,
            created_at,
            expires_at
        FROM road_reports
        WHERE expires_at > NOW()
          AND ST_DWithin(
                geom,
                ST_SetSRID(ST_GeomFromGeoJSON(%s), 4326)::geography,
                %s
          )
        ORDER BY confirmations DESC, severity DESC
        LIMIT 200
    """
    geojson_str = json.dumps(geojson)
    with conn.cursor() as cur:
        cur.execute(sql, (geojson_str, radius_m))
        rows = cur.fetchall()
    reports: list[dict[str, Any]] = []
    for r in rows:
        reports.append(
            {
                "id": r[0],
                "category": r[1],
                "severity": r[2],
                "confidence": float(r[3]) if r[3] is not None else None,
                "confirmations": r[4],
                "summary": r[5],
                "lat": float(r[6]) if r[6] is not None else None,
                "lon": float(r[7]) if r[7] is not None else None,
                "created_at": r[8].isoformat() if r[8] else None,
                "expires_at": r[9].isoformat() if r[9] else None,
            }
        )
    return reports


def _apply_preferences(reports: list[dict[str, Any]], preferences: dict[str, Any]) -> list[dict[str, Any]]:
    # Preferences from the spec: avoid_potholes, night_mode.
    # - avoid_potholes=false => ignore potholes in scoring (user accepts them)
    # - night_mode=false => ignore poor_lighting/insecurity penalties (daytime / not concerned)
    avoid_potholes = bool(preferences.get("avoid_potholes", True))
    night_mode = bool(preferences.get("night_mode", False))
    avoid_floods = bool(preferences.get("avoid_floods", True))
    avoid_closures = bool(preferences.get("avoid_closures", True))

    filtered: list[dict[str, Any]] = []
    for r in reports:
        cat = r.get("category")
        if not avoid_potholes and cat == "pothole":
            continue
        if not avoid_floods and cat == "flood":
            continue
        if not avoid_closures and cat == "road_closure":
            continue
        # For night-sensitive categories, if night_mode is off we keep them but scoring uses time factor;
        # the scoring module already applies a low daytime factor (0.4). No hard filter.
        filtered.append(r)
    return filtered


@app.get("/health")
async def health() -> dict[str, Any]:
    return {"ok": True, "service": "python-geo-ai"}


@app.post("/internal/nlp/parse-report")
async def parse_report(req: ParseRequest) -> dict[str, Any]:
    result = await extract_report_llm(req.text or "")
    result["input_text"] = (req.text or "")[:500]
    return result


@app.post("/internal/routes/score")
async def score_routes(req: ScoreRequest) -> dict[str, Any]:
    now = _now(req.now_iso)
    try:
        candidates = await get_candidate_routes(req.origin, req.destination, req.alternatives)
    except RouterError as e:
        raise HTTPException(status_code=502, detail=str(e))
    except Exception as e:
        raise HTTPException(status_code=502, detail=f"Router error: {e}")

    db_url = get_db_url()
    scored: list[dict[str, Any]] = []
    try:
        with psycopg.connect(db_url) as conn:
            for route in candidates:
                geometry = route.get("geometry")
                if not geometry:
                    reports: list[dict[str, Any]] = []
                else:
                    reports = _fetch_reports_near_geometry(conn, geometry, radius_m=35)
                reports = _apply_preferences(reports, req.preferences)
                night_mode = bool(req.preferences.get("night_mode", False))
                s = score_route(float(route.get("duration_sec", 0.0)), reports, now=now, night_mode=night_mode)
                scored.append(
                    {
                        "id": route.get("id"),
                        "provider": route.get("provider"),
                        "geometry": geometry,
                        "distance_m": round(float(route.get("distance_m", 0.0)), 1),
                        "base_duration_sec": s["base_duration_sec"],
                        "penalty_seconds": s["penalty_seconds"],
                        "effective_duration_sec": s["effective_duration_sec"],
                        "incidents": s["incidents"],
                    }
                )
    except Exception as e:
        # If DB is unavailable, still return routes scored with zero penalties
        # (resilient local behavior) but surface the warning.
        scored = []
        for route in candidates:
            s = score_route(float(route.get("duration_sec", 0.0)), [], now=now)
            scored.append(
                {
                    "id": route.get("id"),
                    "provider": route.get("provider"),
                    "geometry": route.get("geometry"),
                    "distance_m": round(float(route.get("distance_m", 0.0)), 1),
                    "base_duration_sec": s["base_duration_sec"],
                    "penalty_seconds": s["penalty_seconds"],
                    "effective_duration_sec": s["effective_duration_sec"],
                    "incidents": [],
                    "warning": f"DB unavailable for spatial scoring: {e}",
                }
            )

    # Rank by effective duration (lower is better). Keep a stable tie-breaker on base.
    scored.sort(key=lambda r: (r["effective_duration_sec"], r["base_duration_sec"]))

    # Compute "avoided incidents" vs the fastest-by-base route for explanation.
    baseline = min(scored, key=lambda r: r["base_duration_sec"]) if scored else None
    recommended = scored[0] if scored else None
    explanation = None
    if recommended and baseline:
        # annotate avoided incidents
        rec_ids = {str(i.get("id")) for i in recommended.get("incidents", []) if i.get("id")}
        avoided = [i for i in baseline.get("incidents", []) if str(i.get("id")) not in rec_ids]
        recommended["avoided_incidents"] = avoided
        explanation = explain_choice(recommended, baseline)

    return {
        "origin": {"lat": req.origin[0], "lon": req.origin[1]},
        "destination": {"lat": req.destination[0], "lon": req.destination[1]},
        "generated_at": now.isoformat(),
        "provider": scored[0]["provider"] if scored else None,
        "recommended_route_id": recommended["id"] if recommended else None,
        "explanation": explanation,
        "routes": scored,
    }
