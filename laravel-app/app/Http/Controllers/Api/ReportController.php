<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessReportJob;
use App\Models\RoadReport;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ReportController extends Controller
{
    /**
     * POST /api/reports
     * Quick mode: {lat, lon, category, severity, summary?}
     * Text/voice mode: {lat, lon, text} -> dispatched to Python NLP via queue (or sync fallback).
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lon' => ['required', 'numeric', 'between:-180,180'],
            'category' => ['nullable', 'string', 'in:' . implode(',', RoadReport::CATEGORIES)],
            'severity' => ['nullable', 'integer', 'between:1,5'],
            'summary' => ['nullable', 'string', 'max:500'],
            'text' => ['nullable', 'string', 'max:1000'],
            'async' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            return response()->json(['ok' => false, 'errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();
        $lat = (float) $data['lat'];
        $lon = (float) $data['lon'];

        // Mode A (quick): structured report, no AI.
        if (!empty($data['category'])) {
            $category = $data['category'];
            $severity = (int) ($data['severity'] ?? 3);
            $summary = trim((string) ($data['summary'] ?? $this->defaultSummary($category)));
            $summary = $summary !== '' ? mb_substr($summary, 0, 500) : $this->defaultSummary($category);
            $ttlHours = RoadReport::DEFAULT_TTL_HOURS[$category] ?? 24;
            $expiresAt = Carbon::now()->addHours($ttlHours);

            $result = $this->upsertReport($category, $severity, 0.90, $summary, $lat, $lon, $expiresAt, 'manual');

            return response()->json([
                'ok' => true,
                'mode' => 'quick',
                'action' => $result['action'],
                'report_id' => $result['id'],
            ], $result['action'] === 'created' ? 201 : 200);
        }

        // Mode B (text/voice): requires text, goes to NLP pipeline.
        $text = trim((string) ($data['text'] ?? ''));
        if ($text === '') {
            return response()->json([
                'ok' => false,
                'message' => 'Provide either category+severity (quick mode) or text (NLP mode).',
            ], 422);
        }

        $async = (bool) ($data['async'] ?? false);
        if ($async) {
            ProcessReportJob::dispatch($text, $lat, $lon, $request->user()?->id);
            return response()->json([
                'ok' => true,
                'mode' => 'nlp',
                'queued' => true,
                'message' => 'Report queued for NLP extraction.',
            ], 202);
        }

        // Sync path (handy for local dev / when queue worker isn't running).
        try {
            $job = new ProcessReportJob($text, $lat, $lon, $request->user()?->id);
            $job->handle(app(\App\Services\PythonGeoClient::class));
            return response()->json([
                'ok' => true,
                'mode' => 'nlp',
                'queued' => false,
                'message' => 'Report processed.',
            ], 201);
        } catch (\Throwable $e) {
            // Fallback: queue it so it can be retried later.
            ProcessReportJob::dispatch($text, $lat, $lon, $request->user()?->id);
            return response()->json([
                'ok' => true,
                'mode' => 'nlp',
                'queued' => true,
                'message' => 'NLP service unavailable; report queued for retry.',
                'warning' => $e->getMessage(),
            ], 202);
        }
    }

    /**
     * GET /api/reports/active?bbox=minLon,minLat,maxLon,maxLat
     */
    public function active(Request $request)
    {
        $bbox = $request->query('bbox');
        $params = [];
        $where = 'expires_at > NOW()';

        if (is_string($bbox) && $bbox !== '') {
            $parts = array_map('trim', explode(',', $bbox));
            if (count($parts) === 4 && array_reduce($parts, fn($ok, $p) => $ok && is_numeric($p), true)) {
                [$minLon, $minLat, $maxLon, $maxLat] = array_map('floatval', $parts);
                $where .= " AND ST_Intersects(geom, ST_MakeEnvelope(?, ?, ?, ?, 4326)::geography)";
                array_push($params, $minLon, $minLat, $maxLon, $maxLat);
            }
        }

        $rows = DB::select(
            "SELECT id::text as id, category, severity, confidence, confirmations, summary, source,
                    ST_Y(geom::geometry) as lat, ST_X(geom::geometry) as lon,
                    created_at, expires_at
             FROM road_reports
             WHERE {$where}
             ORDER BY created_at DESC
             LIMIT 500",
            $params
        );

        $features = array_map(function ($r) {
            return [
                'type' => 'Feature',
                'geometry' => [
                    'type' => 'Point',
                    'coordinates' => [(float) $r->lon, (float) $r->lat],
                ],
                'properties' => [
                    'id' => $r->id,
                    'category' => $r->category,
                    'severity' => (int) $r->severity,
                    'confidence' => (float) $r->confidence,
                    'confirmations' => (int) $r->confirmations,
                    'summary' => $r->summary,
                    'source' => $r->source,
                    'created_at' => $r->created_at,
                    'expires_at' => $r->expires_at,
                ],
            ];
        }, $rows);

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $features,
        ]);
    }

    private function upsertReport(
        string $category,
        int $severity,
        float $confidence,
        string $summary,
        float $lat,
        float $lon,
        Carbon $expiresAt,
        string $source
    ): array {
        $existing = DB::selectOne(
            "SELECT id::text as id, confirmations, severity, expires_at
             FROM road_reports
             WHERE category = ?
               AND expires_at > NOW()
               AND ST_DWithin(geom, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, 50)
             ORDER BY ST_Distance(geom, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography) ASC
             LIMIT 1",
            [$category, $lon, $lat, $lon, $lat]
        );

        if ($existing) {
            $newConfirmations = ((int) $existing->confirmations) + 1;
            $newSeverity = (int) round((((int) $existing->severity) * ((int) $existing->confirmations) + $severity) / $newConfirmations);
            $newSeverity = max(1, min(5, $newSeverity));
            $existingExpiry = Carbon::parse($existing->expires_at);
            $newExpiry = $existingExpiry->greaterThan($expiresAt) ? $existingExpiry : $expiresAt;

            DB::update(
                "UPDATE road_reports
                 SET confirmations = ?, severity = ?, confidence = GREATEST(confidence, ?), expires_at = ?, updated_at = NOW(),
                     summary = CASE WHEN LENGTH(summary) < 400 THEN summary || ' | ' || ? ELSE summary END
                 WHERE id = ?::uuid",
                [$newConfirmations, $newSeverity, $confidence, $newExpiry, mb_substr($summary, 0, 120), $existing->id]
            );

            return ['action' => 'confirmed', 'id' => $existing->id];
        }

        $id = DB::selectOne(
            "INSERT INTO road_reports (id, category, severity, confidence, confirmations, summary, source, geom, created_at, updated_at, expires_at)
             VALUES (gen_random_uuid(), ?, ?, ?, 1, ?, ?, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, NOW(), NOW(), ?)
             RETURNING id::text as id",
            [$category, $severity, $confidence, $summary, $source, $lon, $lat, $expiresAt]
        );

        return ['action' => 'created', 'id' => $id->id];
    }

    private function defaultSummary(string $category): string
    {
        return match ($category) {
            'pothole' => 'Bache reportado por usuario',
            'flood' => 'Inundación / encharcamiento reportado',
            'road_closure' => 'Cierre vial reportado',
            'insecurity' => 'Zona de inseguridad reportada',
            'poor_lighting' => 'Tramo con poca iluminación',
            'heavy_traffic' => 'Tráfico pesado reportado',
            default => 'Reporte vial',
        };
    }
}
