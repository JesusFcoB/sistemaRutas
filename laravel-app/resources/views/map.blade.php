<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ruta Copiloto — Calidad de Caminos</title>
    <meta name="theme-color" content="#0f172a">
    <link href="https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.css" rel="stylesheet" />
    <script src="https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.js"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <style>
        :root { --bg:#0f172a; --panel:#111827; --muted:#94a3b8; --text:#e5e7eb; --accent:#22c55e; --warn:#f59e0b; --danger:#ef4444; --blue:#3b82f6; }
        * { box-sizing: border-box; }
        body { margin:0; font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; background:var(--bg); color:var(--text); }
        .app { display:grid; grid-template-columns: 360px 1fr; height:100vh; }
        .panel { background:var(--panel); padding:16px; overflow-y:auto; border-right:1px solid #1f2937; }
        .panel h1 { font-size:18px; margin:0 0 4px; }
        .panel .sub { color:var(--muted); font-size:12px; margin-bottom:16px; }
        .section { margin-bottom:14px; padding-bottom:14px; border-bottom:1px solid #1f2937; }
        .section h2 { font-size:13px; margin:0 0 8px; color:#cbd5e1; text-transform:uppercase; letter-spacing:.04em; }
        label { display:block; font-size:12px; color:var(--muted); margin-bottom:4px; }
        input[type="text"], select, textarea { width:100%; padding:8px 10px; border-radius:8px; border:1px solid #334155; background:#0b1220; color:var(--text); font-size:13px; }
        textarea { resize:vertical; min-height:56px; }
        .row { display:flex; gap:8px; }
        .row > * { flex:1; }
        .btn { display:inline-flex; align-items:center; justify-content:center; gap:6px; padding:9px 12px; border-radius:8px; border:1px solid #334155; background:#1f2937; color:var(--text); font-size:13px; cursor:pointer; width:100%; }
        .btn:hover { background:#273449; }
        .btn.primary { background:#16a34a; border-color:#16a34a; color:#052e16; font-weight:600; }
        .btn.primary:hover { background:#22c55e; }
        .btn.small { width:auto; padding:6px 10px; font-size:12px; }
        .btn.link { background:transparent; border-color:#334155; text-decoration:none; }
        .muted { color:var(--muted); font-size:12px; }
        .pill { display:inline-block; padding:2px 8px; border-radius:999px; font-size:11px; background:#1f2937; color:#cbd5e1; }
        .pill.good { background:#052e16; color:#86efac; }
        .pill.warn { background:#451a03; color:#fcd34d; }
        #map { width:100%; height:100%; }
        .legend { font-size:12px; color:var(--muted); line-height:1.7; }
        .dot { display:inline-block; width:10px; height:10px; border-radius:50%; margin-right:6px; vertical-align:middle; }
        .route-card { background:#0b1220; border:1px solid #1f2937; border-radius:10px; padding:10px; margin-bottom:8px; font-size:12px; }
        .route-card.recommended { border-color:#16a34a; box-shadow:0 0 0 1px rgba(34,197,94,.25); }
        .route-card .title { font-weight:600; font-size:13px; margin-bottom:4px; display:flex; justify-content:space-between; align-items:center; }
        .kv { display:flex; justify-content:space-between; color:var(--muted); margin-top:2px; }
        .kv b { color:var(--text); font-weight:500; }
        .explain { background:#052e16; color:#bbf7d0; padding:10px; border-radius:8px; font-size:12px; line-height:1.5; margin-top:8px; }
        .error { background:#450a0a; color:#fecaca; padding:10px; border-radius:8px; font-size:12px; margin-top:8px; }
        .nav-links { display:flex; gap:8px; margin-top:8px; flex-wrap:wrap; }
        .nav-links a { flex:1; text-align:center; padding:8px; border-radius:8px; font-size:12px; text-decoration:none; border:1px solid #334155; color:var(--text); background:#1f2937; }
        .nav-links a:hover { background:#273449; }
        .hint { font-size:11px; color:#64748b; margin-top:6px; line-height:1.4; }
        .status { font-size:11px; color:#94a3b8; min-height:16px; margin-top:6px; }
        .coords { font-size:11px; color:#64748b; margin-top:4px; font-variant-numeric: tabular-nums; }
        @media (max-width: 900px) {
            .app { grid-template-columns: 1fr; grid-template-rows: 52vh 1fr; height:auto; min-height:100vh; }
            .panel { border-right:none; border-top:1px solid #1f2937; order:2; }
            #map { order:1; min-height:52vh; }
        }
    </style>
</head>
<body>
<div class="app" x-data="rutaCopiloto()" x-init="init()">
    <aside class="panel">
        <h1>Ruta Copiloto</h1>
        <div class="sub">Rutas por calidad real del camino &middot; $0 &middot; independiente</div>

        <div class="section">
            <h2>1. Puntos de ruta</h2>
            <div class="row" style="margin-bottom:8px;">
                <div>
                    <label>Origen (lat, lon)</label>
                    <input type="text" x-model="originText" placeholder="20.6767, -103.3475">
                </div>
            </div>
            <div class="row" style="margin-bottom:8px;">
                <div>
                    <label>Destino (lat, lon)</label>
                    <input type="text" x-model="destText" placeholder="20.6850, -103.3600">
                </div>
            </div>
            <div class="row">
                <button class="btn small" @click="useMyLocation('origin')">Mi ubicación = origen</button>
                <button class="btn small" @click="pickMode = (pickMode === 'origin' ? null : 'origin')" :style="pickMode==='origin'?'border-color:#3b82f6;color:#93c5fd':''">Click origen</button>
                <button class="btn small" @click="pickMode = (pickMode === 'dest' ? null : 'dest')" :style="pickMode==='dest'?'border-color:#f59e0b;color:#fcd34d':''">Click destino</button>
            </div>
            <div class="hint">Tip: activa "Click origen/destino" y toca el mapa. También puedes arrastrar los marcadores.</div>
        </div>

        <div class="section">
            <h2>2. Preferencias</h2>
            <label><input type="checkbox" x-model="prefs.avoid_potholes"> Evitar baches</label>
            <label><input type="checkbox" x-model="prefs.avoid_floods"> Evitar inundaciones</label>
            <label><input type="checkbox" x-model="prefs.avoid_closures"> Evitar cierres viales</label>
            <label><input type="checkbox" x-model="prefs.night_mode"> Modo noche (penaliza inseguridad/iluminación)</label>
            <div style="margin-top:10px;">
                <button class="btn primary" @click="evaluateRoute()" :disabled="loading">
                    <span x-text="loading ? 'Calculando...' : 'Evaluar rutas'"></span>
                </button>
            </div>
            <div class="status" x-text="status"></div>
        </div>

        <div class="section" x-show="routes.length > 0">
            <h2>3. Comparación</h2>
            <template x-for="(r, idx) in routes" :key="r.id">
                <div class="route-card" :class="r.id === recommendedId ? 'recommended' : ''">
                    <div class="title">
                        <span>
                            <span class="dot" :style="'background:' + routeColor(r.id)"></span>
                            <span x-text="r.id === recommendedId ? 'Recomendada' : (idx === 0 ? 'Alternativa' : 'Alternativa ' + (idx+1))"></span>
                        </span>
                        <span class="pill" :class="r.id === recommendedId ? 'good' : ''" x-text="r.id === recommendedId ? 'Menor costo efectivo' : ''"></span>
                    </div>
                    <div class="kv"><span>Tiempo base</span><b x-text="fmtSec(r.base_duration_sec)"></b></div>
                    <div class="kv"><span>Penalización</span><b x-text="'+' + fmtSec(r.penalty_seconds)"></b></div>
                    <div class="kv"><span>Costo efectivo</span><b x-text="fmtSec(r.effective_duration_sec)"></b></div>
                    <div class="kv"><span>Distancia</span><b x-text="(r.distance_m/1000).toFixed(2) + ' km'"></b></div>
                    <div class="kv"><span>Incidentes en ruta</span><b x-text="(r.incidents||[]).length"></b></div>
                </div>
            </template>
            <div class="explain" x-show="explanation" x-text="explanation"></div>
            <div class="nav-links" x-show="recommendedId">
                <a :href="navUrl('google')" target="_blank" rel="noopener">Abrir en Google Maps</a>
                <a :href="navUrl('waze')" target="_blank" rel="noopener">Abrir en Waze</a>
                <a :href="navUrl('om')" target="_blank" rel="noopener">Organic Maps</a>
            </div>
            <div class="hint">Los enlaces incluyen un punto intermedio de la ruta recomendada como waypoint (aproximación; no es acoplamiento con apps de conductor).</div>
        </div>

        <div class="section">
            <h2>4. Reportar incidente</h2>
            <div class="muted" style="margin-bottom:8px;">Haz clic en el mapa para ubicar el reporte (o usa tu ubicación).</div>
            <div class="coords" x-text="reportPoint ? ('Punto: ' + reportPoint.lat.toFixed(5) + ', ' + reportPoint.lon.toFixed(5)) : 'Sin punto seleccionado'"></div>
            <div style="margin-top:8px;">
                <label>Categoría (modo rápido)</label>
                <select x-model="report.category">
                    <option value="pothole">Bache (pothole)</option>
                    <option value="flood">Inundación (flood)</option>
                    <option value="road_closure">Cierre vial (road_closure)</option>
                    <option value="insecurity">Inseguridad (insecurity)</option>
                    <option value="poor_lighting">Poca iluminación (poor_lighting)</option>
                    <option value="heavy_traffic">Tráfico pesado (heavy_traffic)</option>
                </select>
            </div>
            <div style="margin-top:8px;">
                <label>Severidad: <b x-text="report.severity"></b> / 5</label>
                <input type="range" min="1" max="5" x-model.number="report.severity" style="width:100%;">
            </div>
            <div style="margin-top:8px;">
                <label>Resumen (opcional)</label>
                <input type="text" x-model="report.summary" placeholder="Ej. bache profundo carril derecho">
            </div>
            <div class="row" style="margin-top:8px;">
                <button class="btn" @click="submitQuickReport()" :disabled="reporting">Enviar reporte rápido</button>
                <button class="btn small" @click="useMyLocation('report')">Usar mi ubicación</button>
            </div>
            <details style="margin-top:10px;">
                <summary class="muted" style="cursor:pointer;">Modo texto (NLP / IA asíncrona)</summary>
                <div style="margin-top:8px;">
                    <label>Describe el incidente</label>
                    <textarea x-model="report.text" placeholder="Ej. Hay un cráter enorme en Av. Hidalgo casi esquina con Juárez"></textarea>
                    <div class="row" style="margin-top:8px;">
                        <button class="btn" @click="submitTextReport()" :disabled="reporting">Enviar texto a NLP</button>
                    </div>
                    <div class="hint">Si no hay API key de IA configurada, el servicio usa un clasificador por palabras clave (fallback local).</div>
                </div>
            </details>
            <div class="status" x-text="reportStatus"></div>
        </div>

        <div class="section" style="border-bottom:none; padding-bottom:0;">
            <h2>Leyenda</h2>
            <div class="legend">
                <div><span class="dot" style="background:#22c55e"></span>Ruta recomendada (menor costo efectivo)</div>
                <div><span class="dot" style="background:#3b82f6"></span>Ruta alternativa</div>
                <div><span class="dot" style="background:#ef4444"></span>Bache / cierre / inundación</div>
                <div><span class="dot" style="background:#f59e0b"></span>Tráfico / inseguridad / poca luz</div>
            </div>
            <div class="hint" style="margin-top:10px;">Motor: <span x-text="meta.provider || '—'"></span> &middot; Fuente mapa: OpenFreeMap/OSM &middot; Sin APIs de pago.</div>
        </div>
    </aside>

    <main id="map"></main>
</div>
<script>
function rutaCopiloto() {
    return {
        map: null,
        originText: '20.6767, -103.3475',
        destText: '20.6710, -103.3600',
        origin: { lat: 20.6767, lon: -103.3475 },
        dest: { lat: 20.6710, lon: -103.3600 },
        pickMode: null, // 'origin' | 'dest' | 'report' | null
        loading: false,
        status: '',
        routes: [],
        recommendedId: null,
        explanation: '',
        meta: {},
        prefs: { avoid_potholes: true, avoid_floods: true, avoid_closures: true, night_mode: false },
        report: { category: 'pothole', severity: 3, summary: '', text: '' },
        reportPoint: null,
        reporting: false,
        reportStatus: '',
        markers: { origin: null, dest: null, report: null },
        reportRefreshTimer: null,

        init() {
            this.map = new maplibregl.Map({
                container: 'map',
                style: 'https://tiles.openfreemap.org/styles/liberty',
                center: [-103.3475, 20.6767],
                zoom: 13
            });
            this.map.addControl(new maplibregl.NavigationControl(), 'top-right');
            this.map.addControl(new maplibregl.ScaleControl({ unit: 'metric' }));

            this.map.on('load', () => {
                this.ensureRouteLayers();
                this.ensureReportLayers();
                this.syncMarkersFromInputs();
                this.loadActiveReports();
                this.map.on('click', (e) => this.onMapClick(e));
            });

            // Refresh active reports periodically.
            this.reportRefreshTimer = setInterval(() => this.loadActiveReports(), 30000);

            // Initial evaluation for demo.
            setTimeout(() => this.evaluateRoute(), 600);
        },

        parseLatLon(text) {
            if (!text) return null;
            const parts = text.split(',').map(s => parseFloat(s.trim()));
            if (parts.length !== 2 || parts.some(n => Number.isNaN(n))) return null;
            const [lat, lon] = parts;
            if (lat < -90 || lat > 90 || lon < -180 || lon > 180) return null;
            return { lat, lon };
        },

        syncMarkersFromInputs() {
            const o = this.parseLatLon(this.originText);
            const d = this.parseLatLon(this.destText);
            if (o) { this.origin = o; this.setMarker('origin', o, '#3b82f6', 'Origen'); }
            if (d) { this.dest = d; this.setMarker('dest', d, '#f59e0b', 'Destino'); }
        },

        setMarker(kind, point, color, label) {
            if (this.markers[kind]) this.markers[kind].remove();
            const el = document.createElement('div');
            el.style.width = '16px';
            el.style.height = '16px';
            el.style.borderRadius = '50%';
            el.style.background = color;
            el.style.border = '2px solid white';
            el.style.boxShadow = '0 1px 6px rgba(0,0,0,.5)';
            el.title = label;
            const marker = new maplibregl.Marker({ element: el, draggable: true })
                .setLngLat([point.lon, point.lat])
                .addTo(this.map);
            marker.on('dragend', () => {
                const ll = marker.getLngLat();
                const p = { lat: ll.lat, lon: ll.lng };
                if (kind === 'origin') { this.origin = p; this.originText = `${p.lat.toFixed(5)}, ${p.lon.toFixed(5)}`; }
                if (kind === 'dest') { this.dest = p; this.destText = `${p.lat.toFixed(5)}, ${p.lon.toFixed(5)}`; }
                if (kind === 'report') { this.reportPoint = p; }
            });
            this.markers[kind] = marker;
        },

        onMapClick(e) {
            const p = { lat: e.lngLat.lat, lon: e.lngLat.lng };
            if (this.pickMode === 'origin') {
                this.origin = p;
                this.originText = `${p.lat.toFixed(5)}, ${p.lon.toFixed(5)}`;
                this.setMarker('origin', p, '#3b82f6', 'Origen');
                this.pickMode = null;
                return;
            }
            if (this.pickMode === 'dest') {
                this.dest = p;
                this.destText = `${p.lat.toFixed(5)}, ${p.lon.toFixed(5)}`;
                this.setMarker('dest', p, '#f59e0b', 'Destino');
                this.pickMode = null;
                return;
            }
            // Default: set report point.
            this.reportPoint = p;
            this.setMarker('report', p, '#ef4444', 'Reporte');
        },

        async useMyLocation(target) {
            if (!navigator.geolocation) { this.status = 'Geolocalización no disponible.'; return; }
            this.status = 'Obteniendo ubicación...';
            navigator.geolocation.getCurrentPosition((pos) => {
                const p = { lat: pos.coords.latitude, lon: pos.coords.longitude };
                if (target === 'origin') {
                    this.origin = p; this.originText = `${p.lat.toFixed(5)}, ${p.lon.toFixed(5)}`;
                    this.setMarker('origin', p, '#3b82f6', 'Origen');
                } else if (target === 'report') {
                    this.reportPoint = p;
                    this.setMarker('report', p, '#ef4444', 'Reporte');
                } else {
                    this.dest = p; this.destText = `${p.lat.toFixed(5)}, ${p.lon.toFixed(5)}`;
                    this.setMarker('dest', p, '#f59e0b', 'Destino');
                }
                this.map.easeTo({ center: [p.lon, p.lat], zoom: 14 });
                this.status = '';
            }, (err) => {
                this.status = 'No se pudo obtener ubicación: ' + err.message;
            }, { enableHighAccuracy: true, timeout: 8000 });
        },

        ensureRouteLayers() {
            if (!this.map.getSource('routes')) {
                this.map.addSource('routes', { type: 'geojson', data: { type: 'FeatureCollection', features: [] } });
                this.map.addLayer({
                    id: 'routes-casing',
                    type: 'line',
                    source: 'routes',
                    paint: { 'line-color': '#0b1220', 'line-width': 8, 'line-opacity': 0.8 }
                });
                this.map.addLayer({
                    id: 'routes-line',
                    type: 'line',
                    source: 'routes',
                    paint: {
                        'line-color': ['get', 'color'],
                        'line-width': ['case', ['get', 'recommended'], 6, 4],
                        'line-opacity': 0.95
                    }
                });
            }
        },

        ensureReportLayers() {
            if (!this.map.getSource('reports')) {
                this.map.addSource('reports', { type: 'geojson', data: { type: 'FeatureCollection', features: [] } });
                this.map.addLayer({
                    id: 'reports-circle',
                    type: 'circle',
                    source: 'reports',
                    paint: {
                        'circle-radius': ['interpolate', ['linear'], ['get', 'severity'], 1, 5, 5, 11],
                        'circle-color': [
                            'match', ['get', 'category'],
                            'pothole', '#ef4444',
                            'flood', '#06b6d4',
                            'road_closure', '#dc2626',
                            'insecurity', '#f59e0b',
                            'poor_lighting', '#a855f7',
                            'heavy_traffic', '#fb923c',
                            '#94a3b8'
                        ],
                        'circle-opacity': 0.75,
                        'circle-stroke-color': '#111827',
                        'circle-stroke-width': 1.5
                    }
                });
            }

            this.map.on('click', 'reports-circle', (e) => {
                const f = e.features && e.features[0];
                if (!f) return;
                const p = f.properties || {};
                const html = `<strong>${this.catLabel(p.category)}</strong><br>
                    Severidad: ${p.severity}/5<br>
                    Confirmaciones: ${p.confirmations}<br>
                    <span style="color:#64748b">${(p.summary||'').replace(/</g,'&lt;')}</span>`;
                new maplibregl.Popup({ closeButton: true, maxWidth: '260px' })
                    .setLngLat(e.lngLat)
                    .setHTML(html)
                    .addTo(this.map);
            });
            this.map.on('mouseenter', 'reports-circle', () => this.map.getCanvas().style.cursor = 'pointer');
            this.map.on('mouseleave', 'reports-circle', () => this.map.getCanvas().style.cursor = '');
        },

        catLabel(cat) {
            const m = {pothole:'Bache', flood:'Inundación', road_closure:'Cierre vial', insecurity:'Inseguridad', poor_lighting:'Poca iluminación', heavy_traffic:'Tráfico pesado'};
            return m[cat] || cat || 'Reporte';
        },

        async loadActiveReports() {
            try {
                const res = await fetch('/api/reports/active');
                if (!res.ok) return;
                const geojson = await res.json();
                if (this.map.getSource('reports')) {
                    this.map.getSource('reports').setData(geojson);
                }
            } catch (e) { /* silent */ }
        },

        async evaluateRoute() {
            this.syncMarkersFromInputs();
            const o = this.parseLatLon(this.originText);
            const d = this.parseLatLon(this.destText);
            if (!o || !d) { this.status = 'Origen o destino inválido. Usa formato: lat, lon'; return; }
            this.loading = true;
            this.status = 'Consultando rutas y reportes...';
            this.explanation = '';
            try {
                const res = await fetch('/api/routes/evaluate', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({
                        origin: [o.lat, o.lon],
                        destination: [d.lat, d.lon],
                        alternatives: 3,
                        preferences: this.prefs
                    })
                });
                const data = await res.json();
                if (!res.ok || data.ok === false) {
                    throw new Error(data.error || data.message || ('HTTP ' + res.status));
                }
                this.routes = data.routes || [];
                this.recommendedId = data.recommended_route_id || (this.routes[0] && this.routes[0].id);
                this.explanation = data.explanation || '';
                this.meta = { provider: data.provider, cached: data.cached };
                this.renderRoutes();
                this.status = this.routes.length ? `Listo. ${this.routes.length} ruta(s) evaluadas.` : 'No se encontraron rutas.';
            } catch (e) {
                console.error(e);
                this.status = 'Error al evaluar rutas: ' + e.message;
                this.routes = [];
                this.renderRoutes();
            } finally {
                this.loading = false;
            }
        },

        routeColor(routeId) {
            if (routeId === this.recommendedId) return '#22c55e';
            return '#3b82f6';
        },

        renderRoutes() {
            const features = (this.routes || []).filter(r => r.geometry).map((r) => ({
                type: 'Feature',
                properties: { id: r.id, recommended: r.id === this.recommendedId, color: this.routeColor(r.id) },
                geometry: r.geometry
            }));
            const fc = { type: 'FeatureCollection', features };
            if (this.map.getSource('routes')) this.map.getSource('routes').setData(fc);

            // Fit bounds to routes
            const coords = [];
            features.forEach(f => { (f.geometry.coordinates || []).forEach(c => coords.push(c)); });
            if (coords.length > 0) {
                let minX=coords[0][0], minY=coords[0][1], maxX=coords[0][0], maxY=coords[0][1];
                coords.forEach(([x,y]) => { if(x<minX)minX=x; if(y<minY)minY=y; if(x>maxX)maxX=x; if(y>maxY)maxY=y; });
                this.map.fitBounds([[minX,minY],[maxX,maxY]], { padding: 50, maxZoom: 15 });
            }
        },

        fmtSec(s) {
            s = Math.max(0, Math.round(Number(s) || 0));
            const h = Math.floor(s/3600);
            const m = Math.floor((s%3600)/60);
            if (h) return `${h} h ${m} min`;
            if (m) return `${m} min`;
            return `${s} s`;
        },

        navUrl(provider) {
            const o = this.parseLatLon(this.originText);
            const d = this.parseLatLon(this.destText);
            if (!o || !d) return '#';
            // Pick a waypoint from recommended route (middle point) to nudge navigation.
            let wp = null;
            const rec = (this.routes || []).find(r => r.id === this.recommendedId) || this.routes[0];
            if (rec && rec.geometry && rec.geometry.coordinates && rec.geometry.coordinates.length > 4) {
                const coords = rec.geometry.coordinates;
                const mid = coords[Math.floor(coords.length / 2)];
                // coords are [lon, lat]
                wp = { lat: mid[1], lon: mid[0] };
            }

            if (provider === 'google') {
                // https://www.google.com/maps/dir/?api=1&origin=...&destination=...&waypoints=...
                let url = `https://www.google.com/maps/dir/?api=1&origin=${o.lat},${o.lon}&destination=${d.lat},${d.lon}&travelmode=driving`;
                if (wp) url += `&waypoints=${wp.lat},${wp.lon}`;
                return url;
            }
            if (provider === 'waze') {
                // Waze supports destination deep link; waypoint not reliably supported.
                return `https://www.waze.com/ul?ll=${d.lat},${d.lon}&navigate=yes&zoom=17`;
            }
            // Organic Maps / geo: URI (works on mobile with OM installed)
            if (wp) {
                return `https://omaps.app/directions?from=${o.lat},${o.lon}&to=${d.lat},${d.lon}&via=${wp.lat},${wp.lon}&type=vehicle`;
            }
            return `https://omaps.app/directions?from=${o.lat},${o.lon}&to=${d.lat},${d.lon}&type=vehicle`;
        },

        async submitQuickReport() {
            if (!this.reportPoint) { this.reportStatus = 'Selecciona un punto en el mapa.'; return; }
            this.reporting = true;
            this.reportStatus = 'Enviando reporte...';
            try {
                const res = await fetch('/api/reports', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({
                        lat: this.reportPoint.lat,
                        lon: this.reportPoint.lon,
                        category: this.report.category,
                        severity: this.report.severity,
                        summary: this.report.summary || null
                    })
                });
                const data = await res.json();
                if (!res.ok || data.ok === false) throw new Error(data.message || 'Error');
                this.reportStatus = data.action === 'confirmed'
                    ? 'Reporte confirmado (se fusionó con uno cercano).'
                    : 'Reporte registrado.';
                this.report.summary = '';
                await this.loadActiveReports();
            } catch (e) {
                this.reportStatus = 'Error: ' + e.message;
            } finally {
                this.reporting = false;
            }
        },

        async submitTextReport() {
            if (!this.reportPoint) { this.reportStatus = 'Selecciona un punto en el mapa.'; return; }
            const text = (this.report.text || '').trim();
            if (!text) { this.reportStatus = 'Escribe una descripción del incidente.'; return; }
            this.reporting = true;
            this.reportStatus = 'Enviando texto para extracción...';
            try {
                const res = await fetch('/api/reports', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({
                        lat: this.reportPoint.lat,
                        lon: this.reportPoint.lon,
                        text: text,
                        async: false
                    })
                });
                const data = await res.json();
                if (!res.ok || data.ok === false) throw new Error(data.message || data.warning || 'Error');
                this.reportStatus = data.queued ? ('En cola: ' + (data.message||'')) : (data.message || 'Procesado.');
                this.report.text = '';
                await this.loadActiveReports();
            } catch (e) {
                this.reportStatus = 'Error: ' + e.message;
            } finally {
                this.reporting = false;
            }
        }
    };
}
</script>
</body>
</html>
