from __future__ import annotations

import json
import os
from typing import Any

import httpx

from .llm_extractor import classify_keywords, DEFAULT_TTL_BY_CATEGORY

PROMPT = """Eres un extractor de reportes viales. Devuelve SOLO JSON valido (sin markdown) con esta forma exacta:
{
  "category": "pothole | flood | road_closure | insecurity | poor_lighting | heavy_traffic",
  "severity": 1-5,
  "confidence": 0.0-1.0,
  "ttl_hours": entero > 0,
  "reference_text": "lugar o referencia mencionada (o texto corto)",
  "summary": "resumen corto en espanol"
}
Reglas: category debe ser una de las permitidas. severity entero 1-5. No inventes datos; usa lo que diga el texto.
Texto del reporte: """


def _coerce(parsed: dict[str, Any], original_text: str) -> dict[str, Any]:
    allowed = {"pothole", "flood", "road_closure", "insecurity", "poor_lighting", "heavy_traffic"}
    cat = str(parsed.get("category", "")).strip()
    if cat not in allowed:
        return classify_keywords(original_text)
    try:
        sev = int(parsed.get("severity", 3))
    except Exception:
        sev = 3
    sev = max(1, min(5, sev))
    try:
        conf = float(parsed.get("confidence", 0.8))
    except Exception:
        conf = 0.8
    conf = max(0.0, min(1.0, conf))
    try:
        ttl = int(parsed.get("ttl_hours", DEFAULT_TTL_BY_CATEGORY.get(cat, 24)))
    except Exception:
        ttl = DEFAULT_TTL_BY_CATEGORY.get(cat, 24)
    ttl = max(1, min(24 * 60, ttl))
    ref = str(parsed.get("reference_text") or original_text).strip()[:200]
    summary = str(parsed.get("summary") or original_text).strip()[:220]
    return {
        "category": cat,
        "severity": sev,
        "confidence": conf,
        "ttl_hours": ttl,
        "reference_text": ref,
        "summary": summary,
        "source": "llm",
    }


async def _call_groq(text: str, api_key: str) -> dict[str, Any] | None:
    model = os.getenv("GROQ_MODEL", "llama-3.1-8b-instant")
    url = "https://api.groq.com/openai/v1/chat/completions"
    payload = {
        "model": model,
        "temperature": 0.1,
        "response_format": {"type": "json_object"},
        "messages": [
            {"role": "system", "content": "Respondes unicamente JSON valido."},
            {"role": "user", "content": PROMPT + text},
        ],
    }
    try:
        async with httpx.AsyncClient(timeout=15.0) as client:
            r = await client.post(url, headers={"Authorization": f"Bearer {api_key}"}, json=payload)
            r.raise_for_status()
            data = r.json()
        content = data["choices"][0]["message"]["content"]
        return json.loads(content)
    except Exception:
        return None


async def _call_gemini(text: str, api_key: str) -> dict[str, Any] | None:
    model = os.getenv("GEMINI_MODEL", "gemini-2.0-flash-lite")
    url = f"https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent?key={api_key}"
    payload = {
        "contents": [{"parts": [{"text": PROMPT + text}]}],
        "generationConfig": {"temperature": 0.1, "responseMimeType": "application/json"},
    }
    try:
        async with httpx.AsyncClient(timeout=15.0) as client:
            r = await client.post(url, json=payload)
            r.raise_for_status()
            data = r.json()
        content = data["candidates"][0]["content"]["parts"][0]["text"]
        return json.loads(content)
    except Exception:
        return None


async def extract_report_llm(text: str) -> dict[str, Any]:
    """Try Groq then Gemini; fall back to deterministic keywords if no key or on error."""
    text = (text or "").strip()
    if not text:
        return {
            "category": "pothole",
            "severity": 3,
            "confidence": 0.2,
            "ttl_hours": 24,
            "reference_text": "",
            "summary": "Reporte sin texto",
            "source": "empty_fallback",
        }

    groq_key = os.getenv("GROQ_API_KEY", "").strip()
    gemini_key = os.getenv("GEMINI_API_KEY", "").strip()

    if groq_key:
        parsed = await _call_groq(text, groq_key)
        if isinstance(parsed, dict):
            return _coerce(parsed, text)
    if gemini_key:
        parsed = await _call_gemini(text, gemini_key)
        if isinstance(parsed, dict):
            return _coerce(parsed, text)

    # No keys or both failed -> deterministic fallback (spec requirement 7.3).
    return classify_keywords(text)
