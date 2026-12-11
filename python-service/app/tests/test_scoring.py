from __future__ import annotations

from datetime import datetime, timedelta, timezone

from app.services.scoring import (
    score_route,
    incident_penalty,
    confirmation_factor,
    temporal_decay,
    time_factor,
    explain_choice,
)


def _dt(hours_from_now: float, now: datetime) -> datetime:
    return now + timedelta(hours=hours_from_now)


def test_confirmation_factor_caps_and_grows():
    assert confirmation_factor(1) == 1.0
    assert confirmation_factor(2) == 1.25
    assert confirmation_factor(5) == 2.0
    assert confirmation_factor(100) == 2.0


def test_temporal_decay_bounds():
    now = datetime(2026, 1, 1, 12, 0, tzinfo=timezone.utc)
    created = now - timedelta(hours=24)
    expires = now + timedelta(hours=24)  # 50% remaining of 48h
    assert 0.49 < temporal_decay(expires, created, now) < 0.51

    # Near expiry clamps to 0.2
    expires_soon = now + timedelta(hours=1)
    assert temporal_decay(expires_soon, created, now) == 0.2

    # Expired
    expired = now - timedelta(hours=1)
    assert temporal_decay(expired, created, now) == 0.0


def test_time_factor_for_insecurity():
    night = datetime(2026, 1, 1, 22, 0, tzinfo=timezone.utc)
    day = datetime(2026, 1, 1, 12, 0, tzinfo=timezone.utc)
    assert time_factor("insecurity", night) == 1.5
    assert time_factor("insecurity", day) == 0.4
    assert time_factor("pothole", night) == 1.0


def test_incident_penalty_pothole():
    now = datetime(2026, 1, 1, 12, 0, tzinfo=timezone.utc)
    report = {
        "category": "pothole",
        "severity": 4,
        "confirmations": 3,  # factor 1.5
        "created_at": now - timedelta(hours=24),
        "expires_at": now + timedelta(hours=144),  # 144/168 remaining
    }
    p = incident_penalty(report, now)
    # 180 * 4 * 1.5 * (144/168) * 1.0 = 925.714...
    assert 920 < p < 930


def test_score_route_sums_and_effective():
    now = datetime(2026, 1, 1, 12, 0, tzinfo=timezone.utc)
    reports = [
        {"id": "1", "category": "pothole", "severity": 5, "confirmations": 1,
         "created_at": now - timedelta(hours=1), "expires_at": now + timedelta(hours=167)},
        {"id": "2", "category": "heavy_traffic", "severity": 2, "confirmations": 1,
         "created_at": now - timedelta(hours=1), "expires_at": now + timedelta(hours=1)},
    ]
    scored = score_route(600, reports, now=now)
    assert scored["base_duration_sec"] == 600
    assert scored["penalty_seconds"] > 0
    assert scored["effective_duration_sec"] == scored["base_duration_sec"] + scored["penalty_seconds"]
    assert len(scored["incidents"]) == 2


def test_expired_incident_ignored():
    now = datetime(2026, 1, 1, 12, 0, tzinfo=timezone.utc)
    reports = [
        {"id": "1", "category": "flood", "severity": 5, "confirmations": 2,
         "created_at": now - timedelta(hours=50), "expires_at": now - timedelta(hours=1)},
    ]
    scored = score_route(600, reports, now=now)
    assert scored["penalty_seconds"] == 0
    assert scored["incidents"] == []


def test_explain_choice_mentions_avoided():
    recommended = {
        "base_duration_sec": 720,
        "effective_duration_sec": 900,
        "incidents": [],
    }
    baseline = {
        "base_duration_sec": 600,
        "effective_duration_sec": 1500,
        "incidents": [
            {"id": "a", "category": "pothole", "severity": 5},
            {"id": "b", "category": "pothole", "severity": 4},
            {"id": "c", "category": "flood", "severity": 3},
        ],
    }
    text = explain_choice(recommended, baseline)
    assert "Ruta recomendada" in text
    assert "baches" in text
    assert "inundaciones" in text
