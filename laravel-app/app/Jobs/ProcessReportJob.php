<?php

namespace App\Jobs;

use App\Models\RoadReport;
use App\Services\PythonGeoClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $backoff = 10;

    public function __construct(
        public string $text,
        public float $lat,
        public float $lon,
        public ?int $userId = null,
    ) {}

    public function handle(PythonGeoClient $client): void
    {
        $parsed = $client->parseReport($this->text, $this->lat, $this->lon);

        $category = $parsed['category'] ?? 'pothole';
        $allowed = RoadReport::CATEGORIES;
        if (!in_array($category, $allowed, true)) {
            $category = 'pothole';
        }

        $severity = max(1, min(5, (int) ($parsed['severity'] ?? 3)));
        $confidence = max(0, min(1, (float) ($parsed['confidence'] ?? 0.8)));
        $ttlHours = max(1, (int) ($parsed['ttl_hours'] ?? (RoadReport::DEFAULT_TTL_HOURS[$category] ?? 24)));
        $summary = trim((string) ($parsed['summary'] ?? $this->text));
        if ($summary === '') {
            $summary = 'Reporte vial';
        }
        $summary = mb_substr($summary, 0, 500);

        $expiresAt = Carbon::now()->addHours($ttlHours);

        // Deduplicate: same category within 50m and still active -> confirm + bump severity avg + extend expiry.
        $existing = DB::selectOne(
            "SELECT id::text as id, confirmations, severity, expires_at
             FROM road_reports
             WHERE category = ?
               AND expires_at > NOW()
               AND ST_DWithin(geom, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, 50)
             ORDER BY ST_Distance(geom, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography) ASC
             LIMIT 1",
            [$category, $this->lon, $this->lat, $this->lon, $this->lat]
        );

        if ($existing) {
            $newConfirmations = ((int) $existing->confirmations) + 1;
            // rolling-ish average biased to existing but nudged by new report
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

            Log::info('ProcessReportJob: merged into existing report', ['id' => $existing->id, 'category' => $category]);
            return;
        }

        DB::insert(
            "INSERT INTO road_reports (id, user_id, category, severity, confidence, confirmations, summary, source, geom, created_at, updated_at, expires_at)
             VALUES (gen_random_uuid(), ?, ?, ?, ?, 1, ?, 'nlp', ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, NOW(), NOW(), ?)",
            [$this->userId, $category, $severity, $confidence, $summary, $this->lon, $this->lat, $expiresAt]
        );

        Log::info('ProcessReportJob: created report', ['category' => $category, 'severity' => $severity]);
    }
}
