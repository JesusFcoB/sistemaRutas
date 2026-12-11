from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime, timezone
from math import log
from typing import Any, Iterable

# Base penalty in "equivalent seconds" added per incident (spec section 3).
CATEGORY_WEIGHTS_SECONDS: dict[str, float] = {
    "road_closure": 3600.0,
    "flood": 1800.0,
    "heavy_traffic": 240.0,
    "pothole": 180.0,
    "insecurity": 300.0,
    "poor_lighting": 90.0,
}

# Default TTL by category (hours) used when the LLM/client doesn't provide one.
DEFAULT_TTL_HOURS: dict[str, int] = {
    "road_closure": 72,
    "flood": 48,
    "heavy_traffic": 2,
    "pothole": 168,
    "insecurity": 720,
    "poor_lighting": 720,
}

NIGHT_CATEGORIES = {"insecurity", "poor_lighting"}


def is_night(dt: datetime) -> bool:
    # Local-ish heuristic: 20:00-05:59 is treated as night.
    # The caller may pass a localized datetime; if naive/UTC, we still apply hour rule.
    hour = dt.hour
    return hour >= 20 or hour < 6


def time_factor(category: str, when: datetime, night_mode: bool | None = None) -> float:
    if category not in NIGHT_CATEGORIES:
        return 1.0
    if night_mode is None:
        night = is_night(when)
    else:
        night = bool(night_mode)
    return 1.5 if night else 0.4


def confirmation_factor(confirmations: int) -> float:
    c = max(1, int(confirmations or 1))
    return min(2.0, 1.0 + 0.25 * (c - 1))


def temporal_decay(expires_at: datetime, created_at: datetime | None, now: datetime) -> float:
    # Decay = max(0.2, hours_remaining / ttl_hours). If timestamps are missing/messy,
    # fall back to 1.0 (no decay) rather than crashing the scoring request.
    if expires_at.tzinfo is None:
        expires_at = expires_at.replace(tzinfo=timezone.utc)
    if now.tzinfo is None:
        now = now.replace(tzinfo=timezone.utc)
    if created_at is None:
        ttl_hours = max((expires_at - now).total_seconds() / 3600.0, 1.0)
        remaining = ttl_hours
    else:
        if created_at.tzinfo is None:
            created_at = created_at.replace(tzinfo=timezone.utc)
        ttl_hours = max((expires_at - created_at).total_seconds() / 3600.0, 1.0)
        remaining = (expires_at - now).total_seconds() / 3600.0
    if remaining <= 0:
        return 0.0
    return max(0.2, remaining / ttl_hours)


def incident_penalty(report: dict[str, Any], now: datetime, night_mode: bool | None = None) -> float:
    category = str(report.get("category", ""))
    weight = CATEGORY_WEIGHTS_SECONDS.get(category, 60.0)
    severity = float(report.get("severity", 1) or 1)
    severity = min(5.0, max(1.0, severity))
    conf = confirmation_factor(int(report.get("confirmations", 1) or 1))

    expires_at = report.get("expires_at")
    created_at = report.get("created_at")
    if isinstance(expires_at, str):
        expires_at = datetime.fromisoformat(expires_at.replace("Z", "+00:00"))
    if isinstance(created_at, str):
        created_at = datetime.fromisoformat(created_at.replace("Z", "+00:00"))
    if not isinstance(expires_at, datetime):
        # If no expiry is present, assume fresh.
        decay = 1.0
    else:
        decay = temporal_decay(expires_at, created_at if isinstance(created_at, datetime) else None, now)
        if decay == 0.0:
            return 0.0

    tf = time_factor(category, now, night_mode=night_mode)
    return weight * severity * conf * decay * tf


def score_route(
    base_duration_sec: float,
    reports: Iterable[dict[str, Any]],
    now: datetime | None = None,
    night_mode: bool | None = None,
) -> dict[str, Any]:
    """
    night_mode:
      - True  => force night factor for insecurity/poor_lighting (1.5)
      - False => force day factor (0.4)
      - None  => infer from `now` hour (20:00-05:59 is night)
    """
    now = now or datetime.now(timezone.utc)
    incidents: list[dict[str, Any]] = []
    total_penalty = 0.0
    for r in reports:
        p = incident_penalty(r, now, night_mode=night_mode)
        if p <= 0:
            continue
        item = {
            "id": r.get("id"),
            "category": r.get("category"),
            "severity": int(r.get("severity", 1) or 1),
            "confirmations": int(r.get("confirmations", 1) or 1),
            "summary": r.get("summary"),
            "penalty_seconds": round(p, 1),
        }
        incidents.append(item)
        total_penalty += p

    base = float(base_duration_sec or 0.0)
    effective = base + total_penalty
    return {
        "base_duration_sec": round(base, 1),
        "penalty_seconds": round(total_penalty, 1),
        "effective_duration_sec": round(effective, 1),
        "incidents": incidents,
    }


def format_duration(seconds: float) -> str:
    seconds = max(0, int(round(seconds)))
    m, s = divmod(seconds, 60)
    h, m = divmod(m, 60)
    if h:
        return f"{h} h {m} min"
    if m:
        return f"{m} min"
    return f"{s} s"


def explain_choice(recommended: dict[str, Any], baseline: dict[str, Any]) -> str:
    # recommended/baseline are scored route dicts with 'base_duration_sec','effective_duration_sec','incidents'
    rec_eff = float(recommended.get("effective_duration_sec", 0))
    base_eff = float(baseline.get("effective_duration_sec", 0))
    rec_base = float(recommended.get("base_duration_sec", 0))
    base_base = float(baseline.get("base_duration_sec", 0))
    saved = max(0.0, base_eff - rec_eff)
    delta_base = rec_base - base_base

    avoided = recommended.get("avoided_incidents")
    if avoided is None:
        # Compute avoided as baseline incidents not present in recommended (by id) best-effort.
        rec_ids = {str(i.get("id")) for i in recommended.get("incidents", []) if i.get("id")}
        avoided_list = [i for i in baseline.get("incidents", []) if str(i.get("id")) not in rec_ids]
    else:
        avoided_list = avoided

    if not avoided_list or saved <= 0:
        if delta_base <= 30:
            return "Ruta recomendada: es la más rápida y con menor riesgo según reportes vigentes."
        return f"Ruta recomendada: llega antes por ~{format_duration(-delta_base) if delta_base < 0 else format_duration(delta_base)} respecto a la alternativa."

    # Summarize avoided categories.
    counts: dict[str, int] = {}
    labels = {
        "pothole": "baches",
        "flood": "inundaciones",
        "road_closure": "cierres viales",
        "insecurity": "zonas de inseguridad",
        "poor_lighting": "tramos con poca iluminación",
        "heavy_traffic": "tráfico pesado",
    }
    for inc in avoided_list:
        cat = str(inc.get("category", ""))
        counts[cat] = counts.get(cat, 0) + 1
    parts = []
    for cat, n in sorted(counts.items(), key=lambda x: -x[1]):
        parts.append(f"{n} {labels.get(cat, cat)}")
    avoided_text = ", ".join(parts[:3])

    if delta_base > 0:
        return (
            f"Ruta recomendada: +{format_duration(delta_base)} más larga, pero evita {avoided_text} "
            f"(ahorra ~{format_duration(saved)} en costo efectivo)."
        )
    return f"Ruta recomendada: más rápida y además evita {avoided_text} (ahorra ~{format_duration(saved)} en costo efectivo)."
