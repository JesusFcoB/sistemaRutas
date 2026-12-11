from __future__ import annotations

import re
from typing import Any

# Deterministic keyword-based fallback (works offline, no API keys).
# Used when GEMINI_API_KEY/GROQ_API_KEY are empty or the provider call fails.

KEYWORDS: list[tuple[str, list[str], int]] = [
    ("road_closure", ["cierre", "cerrada", "bloqueo", "bloqueada", "cortada", "manifestacion", "marcha"], 5),
    ("flood", ["inundacion", "inundado", "encharcado", "encharcamiento", "agua acumulada", "se desbordo"], 4),
    ("pothole", ["bache", "baches", "crater", "hoyo", "socavon", "tope roto"], 4),
    ("insecurity", ["asalto", "robo", "inseguro", "peligroso", "cristalazo", "asaltan"], 4),
    ("poor_lighting", ["oscuro", "sin luz", "sin iluminacion", "poca luz", "no hay luz"], 3),
    ("heavy_traffic", ["trafico", "mucho trafico", "congestion", "atasco", "parado", "lento"], 3),
]

DEFAULT_TTL_BY_CATEGORY = {
    "road_closure": 72,
    "flood": 48,
    "heavy_traffic": 2,
    "pothole": 168,
    "insecurity": 720,
    "poor_lighting": 720,
}


def _normalize(text: str) -> str:
    t = text.lower().strip()
    # cheap accent folding
    repl = (
        ("á", "a"), ("é", "e"), ("í", "i"), ("ó", "o"), ("ú", "u"),
        ("ü", "u"), ("ñ", "n"),
    )
    for a, b in repl:
        t = t.replace(a, b)
    t = re.sub(r"\s+", " ", t)
    return t


def _extract_severity(text: str, base: int) -> int:
    t = _normalize(text)
    if any(w in t for w in ["enorme", "gigante", "profundo", "muy grande", "peligrosisimo", "intransitable"]):
        return min(5, base + 1)
    if any(w in t for w in ["pequeno", "leve", "minor", "poquito"]):
        return max(1, base - 1)
    # explicit number 1-5
    m = re.search(r"\b([1-5])\b", t)
    if m:
        return int(m.group(1))
    return base


def classify_keywords(text: str) -> dict[str, Any]:
    t = _normalize(text)
    matched_category = "pothole"
    matched_sev = 3
    matched_conf = 0.45
    for category, words, sev in KEYWORDS:
        if any(w in t for w in words):
            matched_category = category
            matched_sev = sev
            matched_conf = 0.72
            break

    severity = _extract_severity(text, matched_sev)
    return {
        "category": matched_category,
        "severity": severity,
        "confidence": matched_conf,
        "ttl_hours": DEFAULT_TTL_BY_CATEGORY.get(matched_category, 24),
        "summary": (text.strip()[:180] or "Reporte vial"),
        "reference_text": text.strip()[:180],
        "source": "keywords_fallback",
    }


def extract_report(text: str) -> dict[str, Any]:
    """Sync entrypoint: deterministic fallback. The async LLM path is in extract_report_llm."""
    return classify_keywords(text)
