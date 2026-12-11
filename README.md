# Ruta Copiloto (MVP)

Monorepo Laravel 11 + Python FastAPI para evaluar rutas por **calidad real del camino** (baches, inundación, cierres, inseguridad, iluminación, tráfico) con costo $0.

## Estructura

- `laravel-app/` — API pública + PWA (Blade + MapLibre GL JS), colas, validación.
- `python-service/` — scoring geoespacial (PostGIS), cliente de ruteo (OSRM/Valhalla/ORS), extracción NLP con fallback por keywords.
- `docker-compose.yml` — PostGIS + FastAPI + Laravel.
- `AGENTS.md` — especificación técnica.

## Requisitos

- Docker + Docker Compose
- (Opcional para dev sin Docker) PHP 8.2+, Composer, Python 3.11+, PostgreSQL+PostGIS

## Levantar con Docker (recomendado)

```bash
cd ruta-copiloto
cp .env.example .env

# Levanta PostGIS + Python + Laravel
docker compose up --build
```

Servicios:
- Laravel (PWA + API): http://localhost:8080
- Python FastAPI: http://localhost:8000/health
- PostGIS: localhost:5432 (db `ruta_copiloto`, user/pass `postgres`)

La primera vez, en otra terminal, corre migraciones y seed dentro del contenedor Laravel:

```bash
docker compose exec laravel-app php artisan migrate --force
docker compose exec laravel-app php artisan db:seed --force
```

> Nota: el contenedor Laravel del compose instala dependencias al arrancar (modo MVP). Para producción se recomienda un Dockerfile dedicado.

## Levantar en local (sin Docker)

### 1) Base de datos
Crea una BD PostgreSQL con PostGIS habilitado (la migración también ejecuta `CREATE EXTENSION postgis`).

### 2) Python service
```bash
cd ruta-copiloto/python-service
python -m venv .venv
# Windows: .venv\Scripts\activate
# Linux/Mac: source .venv/bin/activate
pip install -r requirements.txt

# variables (ejemplo)
set DATABASE_URL=postgresql://postgres:postgres@localhost:5432/ruta_copiloto
set ROUTER_PROVIDER=osrm
set ROUTER_URL=https://router.project-osrm.org

uvicorn app.main:app --reload --port 8000
```

### 3) Laravel app
```bash
cd ruta-copiloto/laravel-app
cp .env.example .env
# Ajusta en .env: DB_* , PYTHON_SERVICE_URL=http://127.0.0.1:8000 , QUEUE_CONNECTION=database
composer install
php artisan key:generate
php artisan migrate
php artisan db:seed
php artisan serve --port=8080
```

Abrir: http://localhost:8080

## Variables de entorno clave

- `PYTHON_SERVICE_URL` — URL del microservicio (Laravel -> Python).
- `ROUTER_PROVIDER` — `osrm` (default, demo pública), `valhalla` (local), `openrouteservice`.
- `ROUTER_URL` — endpoint del router.
- `GEMINI_API_KEY` / `GROQ_API_KEY` — opcionales. Si están vacías, el NLP usa fallback determinista por palabras clave (sin costo, offline-friendly).
- `QUEUE_CONNECTION=database` — para procesar reportes de texto/voz asíncronos.

## Endpoints (Laravel API)

- `POST /api/reports` — crear reporte.
  - Modo rápido (sin IA): `{ "lat": 20.67, "lon": -103.34, "category": "pothole", "severity": 4, "summary": "..." }`
  - Modo texto/NLP: `{ "lat": 20.67, "lon": -103.34, "text": "Hay un bache enorme...", "async": false }`
- `GET /api/reports/active` — GeoJSON de reportes vigentes (`expires_at > NOW()`), opcional `?bbox=minLon,minLat,maxLon,maxLat`.
- `POST /api/routes/evaluate` — evalúa y re-rankea rutas.
  ```json
  {
    "origin": [20.6767, -103.3475],
    "destination": [20.6710, -103.36],
    "alternatives": 3,
    "preferences": { "avoid_potholes": true, "avoid_floods": true, "avoid_closures": true, "night_mode": false }
  }
  ```

## Endpoints internos (Python)

- `GET /health`
- `POST /internal/nlp/parse-report` — extrae `{category,severity,confidence,ttl_hours,summary,...}` (LLM o fallback keywords).
- `POST /internal/routes/score` — pide rutas al router, cruza con PostGIS (`ST_DWithin` 35m) y calcula `CostoEfectivo`.

## Fórmula de scoring

`CostoEfectivo = DuraciónBaseSeg + Σ (W_cat × Severidad × FactorConfirmación × DecaimientoTemporal × FactorHorario)`

- `W_cat`: closure=3600, flood=1800, heavy_traffic=240, pothole=180, insecurity=300, poor_lighting=90
- `FactorConfirmación = min(2.0, 1 + 0.25*(confirmations-1))`
- `DecaimientoTemporal = max(0.2, horas_restantes / ttl_hours)`
- `FactorHorario` (insecurity/poor_lighting): 1.5 de noche (20:00-05:59) / 0.4 de día; otros = 1.0

## Tests

Python (scoring):
```bash
cd ruta-copiloto/python-service
pytest -q
```

Laravel (feature tests, mockean Python):
```bash
cd ruta-copiloto/laravel-app
php artisan test
```

## Cola (reportes NLP asíncronos)

Para procesar jobs en background:
```bash
cd ruta-copiloto/laravel-app
php artisan queue:work
```

## Notas MVP / límites

- Sin scraping ni acoplamiento con apps de conductor. Solo deep links a Google Maps / Waze / Organic Maps.
- Costo $0: OSRM demo pública / tiles OpenFreeMap / PostGIS / LLM opcional con free tier.
- La IA NO está en la ruta crítica de ruteo: solo se usa al procesar reportes de texto/voz.
- Para Fase 3 (motor propio), habilitar el servicio `valhalla` en `docker-compose.yml` y descargar un extracto `.osm.pbf` regional.
