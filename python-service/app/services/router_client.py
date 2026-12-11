from __future__ import annotations

import os
from typing import Any

import httpx


class RouterError(RuntimeError):
    pass


def _decode_polyline(polyline: str, precision: int = 6) -> list[list[float]]:
    """Decode a polyline (OSRM/Valhalla default precision 6/5) into [lon, lat] coords."""
    coordinates: list[list[float]] = []
    index = lat = lng = 0
    factor = 10 ** precision
    length = len(polyline)
    while index < length:
        for is_lat in (True, False):
            result = shift = 0
            while True:
                if index >= length:
                    break
                b = ord(polyline[index]) - 63
                index += 1
                result |= (b & 0x1F) << shift
                shift += 5
                if b < 0x20:
                    break
            delta = ~(result >> 1) if (result & 1) else (result >> 1)
            if is_lat:
                lat += delta
            else:
                lng += delta
        coordinates.append([lng / factor, lat / factor])
    return coordinates


async def _routes_osrm(origin: tuple[float, float], destination: tuple[float, float], alternatives: int = 3) -> list[dict[str, Any]]:
    # origin/destination are (lat, lon)
    base = os.getenv("ROUTER_URL", "https://router.project-osrm.org").rstrip("/")
    o_lat, o_lon = origin
    d_lat, d_lon = destination
    url = f"{base}/route/v1/driving/{o_lon},{o_lat};{d_lon},{d_lat}"
    params = {
        "alternatives": "true" if alternatives > 1 else "false",
        "overview": "full",
        "geometries": "geojson",
        "steps": "false",
    }
    async with httpx.AsyncClient(timeout=20.0) as client:
        r = await client.get(url, params=params)
        r.raise_for_status()
        data = r.json()
    if data.get("code") != "Ok":
        raise RouterError(f"OSRM error: {data.get('code')}")
    routes: list[dict[str, Any]] = []
    for i, route in enumerate(data.get("routes", [])[:alternatives]):
        routes.append(
            {
                "id": f"osrm-{i+1}",
                "provider": "osrm",
                "duration_sec": float(route.get("duration", 0.0)),
                "distance_m": float(route.get("distance", 0.0)),
                "geometry": route.get("geometry"),  # GeoJSON LineString
            }
        )
    if not routes:
        raise RouterError("OSRM returned no routes")
    return routes


async def _routes_valhalla(origin: tuple[float, float], destination: tuple[float, float], alternatives: int = 3) -> list[dict[str, Any]]:
    base = os.getenv("ROUTER_URL", "http://valhalla:8002").rstrip("/")
    url = f"{base}/route"
    o_lat, o_lon = origin
    d_lat, d_lon = destination
    body = {
        "locations": [
            {"lat": o_lat, "lon": o_lon},
            {"lat": d_lat, "lon": d_lon},
        ],
        "costing": "auto",
        "alternates": max(0, alternatives - 1),
        "directions_options": {"units": "kilometers"},
    }
    async with httpx.AsyncClient(timeout=30.0) as client:
        r = await client.post(url, json=body)
        r.raise_for_status()
        data = r.json()
    trips = [data.get("trip")] if data.get("trip") else []
    # Valhalla returns alternates in `alternates` list sometimes; normalize.
    for alt in data.get("alternates", []) or []:
        if isinstance(alt, dict) and alt.get("trip"):
            trips.append(alt["trip"])
        elif isinstance(alt, dict):
            trips.append(alt)
    routes: list[dict[str, Any]] = []
    for i, trip in enumerate(trips[:alternatives]):
        if not trip:
            continue
        legs = trip.get("legs") or []
        duration = sum(float(leg.get("summary", {}).get("time", 0.0)) for leg in legs)
        distance_km = sum(float(leg.get("summary", {}).get("length", 0.0)) for leg in legs)
        # Valhalla encodes per-leg polyline (precision 6). Merge.
        coords: list[list[float]] = []
        for leg in legs:
            shape = leg.get("shape")
            if isinstance(shape, str) and shape:
                coords.extend(_decode_polyline(shape, precision=6))
        if not coords:
            continue
        routes.append(
            {
                "id": f"valhalla-{i+1}",
                "provider": "valhalla",
                "duration_sec": duration,
                "distance_m": distance_km * 1000.0,
                "geometry": {"type": "LineString", "coordinates": coords},
            }
        )
    if not routes:
        raise RouterError("Valhalla returned no routes")
    return routes


async def _routes_openrouteservice(origin: tuple[float, float], destination: tuple[float, float], alternatives: int = 3) -> list[dict[str, Any]]:
    base = os.getenv("ROUTER_URL", "https://api.openrouteservice.org").rstrip("/")
    url = f"{base}/v2/directions/driving-car/geojson"
    api_key = os.getenv("ORS_API_KEY", "")
    o_lat, o_lon = origin
    d_lat, d_lon = destination
    body = {
        "coordinates": [[o_lon, o_lat], [d_lon, d_lat]],
        "alternative_routes": {"target_count": max(2, alternatives), "share_factor": 0.6, "weight_factor": 1.4},
    }
    headers = {"Authorization": api_key} if api_key else {}
    async with httpx.AsyncClient(timeout=30.0) as client:
        r = await client.post(url, json=body, headers=headers)
        r.raise_for_status()
        data = r.json()
    routes: list[dict[str, Any]] = []
    for i, feat in enumerate((data.get("features") or [])[:alternatives]):
        props = feat.get("properties", {})
        summary = props.get("summary", {})
        routes.append(
            {
                "id": f"ors-{i+1}",
                "provider": "openrouteservice",
                "duration_sec": float(summary.get("duration", 0.0)),
                "distance_m": float(summary.get("distance", 0.0)),
                "geometry": feat.get("geometry"),
            }
        )
    if not routes:
        raise RouterError("ORS returned no routes")
    return routes


async def get_candidate_routes(origin: tuple[float, float], destination: tuple[float, float], alternatives: int = 3) -> list[dict[str, Any]]:
    provider = os.getenv("ROUTER_PROVIDER", "osrm").strip().lower()
    if provider == "valhalla":
        return await _routes_valhalla(origin, destination, alternatives)
    if provider in ("openrouteservice", "ors"):
        return await _routes_openrouteservice(origin, destination, alternatives)
    # default osrm
    return await _routes_osrm(origin, destination, alternatives)
