# AGENTS.md — Copiloto de Rutas y Calidad de Caminos (Laravel PHP + Python)

## 1. Visión y Alcance del Sistema
Construir una aplicación web progresiva (PWA) ligera de **costo $0/mes** que funcione como copiloto externo para conductores y repartidores (ej. operación en DiDi / logística local), evaluando rutas alternativas según la **calidad real del camino** y no solo el tiempo mínimo.

### Arquitectura Híbrida (Laravel + Python)
* **Laravel (PHP 8.2+):** Núcleo de la aplicación, autenticación, panel/PWA con Blade + MapLibre GL JS, gestión de usuarios, caché y orquestador de endpoints públicos.
* **Python (FastAPI):** Microservicio especializado en análisis geoespacial (`Shapely` / `GeoPandas`), extracción de entidades con IA (Gemini Flash-Lite / Groq) y algoritmo de penalización de rutas.

### Límites Obligatorios (Reglas de Negocio)
* **Cero acoplamiento con apps cerradas:** NO se hace *scraping*, lectura de pantalla ni automatización sobre la app de conductor de DiDi. El sistema funciona como herramienta independiente: recibe `origen` y `destino`, evalúa rutas y lanza la navegación hacia Google Maps, Waze u Organic Maps mediante enlaces con *waypoints*.
* **Costo $0 estricto:** Todas las piezas deben operar con herramientas open-source o capas gratuitas (Free Tier) sin dependencias comerciales obligatorias.
* **IA fuera de la ruta crítica:** El modelo de lenguaje (LLM) se ejecuta **únicamente de forma asíncrona (Laravel Queues -> Python)** al recibir un reporte de texto o voz. El cálculo de rutas se resuelve 100% con consultas espaciales rápidas y matemáticas deterministas.

---

## 2. Stack Tecnológico ($0)

| Capa | Tecnología | Rol en el sistema |
| :--- | :--- | :--- |
| **Core Web & API Gateway** | **Laravel 11 (PHP 8.2+)** | Rutas API, vistas PWA (Blade + Alpine.js/Tailwind), colas asíncronas (`php artisan queue:work`) y validación. |
| **Microservicio IA & Geo** | **Python 3.11+ (FastAPI)** | Extracción NLP desde texto/audio, geocodificación y cálculo de puntuación/re-ranking espacial de rutas. |
| **Frontend Mapa** | **MapLibre GL JS** + OpenFreeMap | Renderizado de mapa vectorizado sin token comercial, trazo de rutas comparadas y pines de incidentes. |
| **Base de Datos Espacial** | **PostgreSQL + PostGIS** (Neon / Supabase Free Tier) | Almacenamiento de reportes georreferenciados, índices GIST y consultas de intersección (`ST_DWithin`). |
| **Motor de Rutas** | **Valhalla** (Docker + `.osm.pbf`) o **OSRM** / **OpenRouteService** | Cálculo de rutas alternativas con datos de OpenStreetMap. |
| **IA (NLP / Voz)** | **Google Gemini Flash-Lite** o **Groq** (Free Tier) | Estructuración JSON estricta de reportes informales de usuarios. |

---

## 3. Flujo de Datos Completo

### Flujo A: Ingesta y Estructuración de Reportes (Laravel -> Cola -> Python)
1. **Entrada en Laravel (`POST /api/reports`):**
   * **Modo rápido (0 tokens de IA):** El usuario toca el mapa en la PWA, elige categoría (`pothole`, `flood`, `road_closure`, `insecurity`, `poor_lighting`, `heavy_traffic`) y severidad (1–5). Laravel lo guarda directo en PostGIS.
   * **Modo texto / voz:** El usuario envía un comentario libre (*"Hay un cráter en Av. Hidalgo casi esquina con Juárez"*) + ubicación GPS. Laravel despacha un Job (`ProcessReportJob`) hacia el microservicio en Python.
2. **Extracción con LLM en Python (`POST /internal/nlp/parse-report`):**
   Python invoca Gemini Flash-Lite o Groq exigiendo respuesta JSON estricta:
   ```json
   {
     "category": "pothole | flood | road_closure | insecurity | poor_lighting | heavy_traffic",
     "severity": 4,
     "confidence": 0.9,
     "ttl_hours": 168,
     "reference_text": "Av. Hidalgo esquina con Juárez",
     "summary": "Bache profundo con riesgo de daño vehicular"
   }
   ```
3. **Deduplicación / Confirmación en PostGIS:** Antes de insertar un registro nuevo, verificar si existe un reporte activo de la misma categoría a menos de **50 metros** (`ST_DWithin`):
   * Si existe: incrementar `confirmations + 1`, actualizar promedio de `severity` y extender `expires_at`.
   * Si no existe: insertar nuevo punto en `road_reports`.

### Flujo B: Evaluación y Re-ranking de Rutas (Laravel -> Python)
1. El frontend solicita a Laravel `POST /api/routes/evaluate` con `origin`, `destination` y preferencias (`avoid_potholes`, `night_mode`).
2. Laravel consulta caché (Redis/DB) o delega al microservicio Python (`POST /internal/routes/score`).
3. Python solicita **2 a 3 rutas candidatas** al motor de rutas (Valhalla / OSRM / OpenRouteService) con sus geometrías (`LineString`).
4. Cruza cada polilínea contra `road_reports` vigentes (`expires_at > NOW()`) en un radio de **35 metros** (`ST_DWithin`).
5. Calcula el **Costo Efectivo** en segundos equivalentes:

   $$\text{CostoEfectivo} = \text{DuraciónBaseSeg} + \sum_{i} \text{Penalización}_i$$

   Donde cada incidente $i$ aporta:

   $$\text{Penalización}_i = W_{\text{cat}} \times \text{Severidad}_i \times \text{FactorConfirmación}_i \times \text{DecaimientoTemporal}_i \times \text{FactorHorario}_i$$

   * $W_{\text{cat}}$ (segundos base): `road_closure` = 3600, `flood` = 1800, `pothole` = 180, `heavy_traffic` = 240, `poor_lighting` = 90, `insecurity` = 300.
   * $\text{FactorConfirmación} = \min(2.0,\ 1 + 0.25 \times (\text{confirmations} - 1))$.
   * $\text{DecaimientoTemporal} = \max(0.2,\ \frac{\text{horas\_restantes}}{\text{ttl\_hours}})$.
   * $\text{FactorHorario}$: para `insecurity` y `poor_lighting`, vale `1.5` entre 20:00 y 05:59, y `0.4` durante el día.
6. **Respuesta:** Devuelve las rutas ordenadas por menor `CostoEfectivo`, las alertas encontradas y una explicación clara (ej. *"Ruta recomendada: +2 min más larga, pero evita 3 reportes de baches profundos"*).

---

## 4. Esquema de Base de Datos (`database/migrations/..._create_road_reports_table.php`)

```sql
CREATE EXTENSION IF NOT EXISTS postgis;

CREATE TABLE road_reports (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id BIGINT NULL,
    category VARCHAR(32) NOT NULL CHECK (
        category IN ('pothole', 'flood', 'road_closure', 'insecurity', 'poor_lighting', 'heavy_traffic')
    ),
    severity SMALLINT NOT NULL CHECK (severity BETWEEN 1 AND 5),
    confidence NUMERIC(3,2) DEFAULT 0.80,
    confirmations INT NOT NULL DEFAULT 1,
    summary TEXT NOT NULL,
    geom GEOGRAPHY(Point, 4326) NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    expires_at TIMESTAMPTZ NOT NULL
);

CREATE INDEX idx_road_reports_geom ON road_reports USING GIST (geom);
CREATE INDEX idx_road_reports_active ON road_reports (expires_at, category);
```

---

## 5. Estructura de Carpetas del Monorepo

```text
/
├── AGENTS.md                        # Este documento de contexto y reglas
├── docker-compose.yml               # Orquestación local: PHP/Laravel, Python FastAPI, PostGIS, Valhalla
├── .env.example                     # DB_CONNECTION=pgsql, PYTHON_SERVICE_URL, GEMINI_API_KEY, ROUTER_URL
├── laravel-app/                     # Aplicación principal en Laravel 11
│   ├── app/
│   │   ├── Http/Controllers/Api/
│   │   │   ├── ReportController.php # POST /api/reports, GET /api/reports/active
│   │   │   └── RouteController.php  # POST /api/routes/evaluate
│   │   ├── Jobs/
│   │   │   └── ProcessReportJob.php # Envía reportes de texto/voz a Python asíncronamente
│   │   └── Services/
│   │       └── PythonGeoClient.php  # Cliente HTTP (Http::timeout) hacia FastAPI
│   ├── database/migrations/
│   │   └── 2026_01_01_000001_create_road_reports_table.php
│   └── resources/views/
│       └── map.blade.php            # Interfaz PWA con MapLibre GL JS + Alpine.js
└── python-service/                  # Microservicio de IA y Cálculo Espacial
    ├── requirements.txt             # fastapi, uvicorn, psycopg[binary], httpx, pydantic, google-genai
    └── app/
        ├── main.py                  # Endpoints internos /internal/nlp/parse y /internal/routes/score
        ├── services/
        │   ├── llm_extractor.py     # Extracción JSON con Gemini/Groq + fallback por regex/keywords
        │   ├── router_client.py     # Consulta rutas candidatas a Valhalla / OSRM
        │   └── scoring.py           # Lógica matemática pura de CostoEfectivo y cruce espacial
        └── tests/
            └── test_scoring.py      # Tests unitarios con pytest para validar penalizaciones
```

---

## 6. Plan de Implementación por Fases (Para Antigravity / OpenCode)

* **Fase 1 (MVP Local Funcional):**
  1. Crear la migración PostGIS en `laravel-app` y un *Seeder* con incidentes de prueba.
  2. Implementar `python-service` con `/internal/routes/score` conectado a OSRM/Valhalla y cruce espacial en PostGIS.
  3. Crear `ReportController` y `RouteController` en Laravel + vista `map.blade.php` con MapLibre GL JS mostrando ruta rápida vs. ruta recomendada y botón de lanzamiento a Google Maps / Waze.
* **Fase 2 (IA y Procesamiento Asíncrono):**
  1. Configurar `ProcessReportJob` en Laravel (`QUEUE_CONNECTION=database`).
  2. Implementar `llm_extractor.py` en Python con Gemini Flash-Lite / Groq (con fallback local por palabras clave si no hay API key en `.env`).
* **Fase 3 (Motor Propio Sin Cuotas):**
  1. Añadir contenedor de **Valhalla** al `docker-compose.yml` con el extracto `.osm.pbf` regional (ej. `mexico-latest.osm.pbf` o subregión de Geofabrik) penalizando calles sin pavimentar (`surface=unpaved`) o sin iluminación (`lit=no`).

---

## 7. Directivas Estrictas para Antigravity / OpenCode
1. **Responsabilidades bien separadas:** Laravel maneja HTTP público, validación (`FormRequest`), colas y vistas; Python maneja exclusivamente cálculo espacial, llamadas al motor de rutas e inferencia de IA.
2. **Sin dependencias de pago:** Usar únicamente MapLibre GL JS con tiles abiertos, PostGIS y APIs gratuitas.
3. **Resiliencia en local:** Si `GEMINI_API_KEY` o `GROQ_API_KEY` están vacías, `llm_extractor.py` debe usar un clasificador determinista por palabras clave para permitir probar todo el flujo offline.
4. **Tests y verificación:** Incluir `pytest` para `scoring.py` en Python y *Feature Tests* en Laravel (`php artisan test`), indicando siempre los comandos exactos para levantar ambos servicios.