<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

class RoadReportSeeder extends Seeder
{
    /**
     * Seed a handful of demo incidents around Guadalajara Centro.
     * Coordinates are (lat, lon) but PostGIS POINT expects (lon, lat).
     */
    public function run(): void
    {
        $now = Carbon::now();

        $reports = [
            [
                'category' => 'pothole',
                'severity' => 5,
                'confidence' => 0.95,
                'confirmations' => 4,
                'summary' => 'Bache profundo con riesgo de daño vehicular',
                'lat' => 20.6767,
                'lon' => -103.3475,
                'ttl_hours' => 168,
                'source' => 'seed',
            ],
            [
                'category' => 'pothole',
                'severity' => 3,
                'confidence' => 0.80,
                'confirmations' => 2,
                'summary' => 'Bache mediano en carril derecho',
                'lat' => 20.6735,
                'lon' => -103.3440,
                'ttl_hours' => 168,
                'source' => 'seed',
            ],
            [
                'category' => 'flood',
                'severity' => 4,
                'confidence' => 0.90,
                'confirmations' => 3,
                'summary' => 'Encharcamiento que cubre medio carril',
                'lat' => 20.6800,
                'lon' => -103.3500,
                'ttl_hours' => 48,
                'source' => 'seed',
            ],
            [
                'category' => 'road_closure',
                'severity' => 5,
                'confidence' => 0.99,
                'confirmations' => 6,
                'summary' => 'Cierre vial por obra, desvío obligatorio',
                'lat' => 20.6710,
                'lon' => -103.3380,
                'ttl_hours' => 72,
                'source' => 'seed',
            ],
            [
                'category' => 'insecurity',
                'severity' => 4,
                'confidence' => 0.75,
                'confirmations' => 5,
                'summary' => 'Zona con reportes de asaltos nocturnos',
                'lat' => 20.6685,
                'lon' => -103.3560,
                'ttl_hours' => 720,
                'source' => 'seed',
            ],
            [
                'category' => 'poor_lighting',
                'severity' => 3,
                'confidence' => 0.85,
                'confirmations' => 2,
                'summary' => 'Tramo oscuro, luminarias fuera de servicio',
                'lat' => 20.6695,
                'lon' => -103.3540,
                'ttl_hours' => 720,
                'source' => 'seed',
            ],
            [
                'category' => 'heavy_traffic',
                'severity' => 3,
                'confidence' => 0.70,
                'confirmations' => 8,
                'summary' => 'Congestión frecuente en hora pico',
                'lat' => 20.6750,
                'lon' => -103.3420,
                'ttl_hours' => 2,
                'source' => 'seed',
            ],
        ];

        foreach ($reports as $r) {
            $expiresAt = $now->copy()->addHours($r['ttl_hours']);

            // Avoid duplicating seed rows if run multiple times.
            $exists = DB::selectOne(
                "SELECT id FROM road_reports
                 WHERE source = 'seed' AND category = ? AND summary = ?
                   AND ST_DWithin(geom, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, 10)
                 LIMIT 1",
                [$r['category'], $r['summary'], $r['lon'], $r['lat']]
            );
            if ($exists) {
                continue;
            }

            DB::insert(
                "INSERT INTO road_reports (id, category, severity, confidence, confirmations, summary, source, geom, created_at, updated_at, expires_at)
                 VALUES (gen_random_uuid(), ?, ?, ?, ?, ?, ?, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, NOW(), NOW(), ?)",
                [
                    $r['category'],
                    $r['severity'],
                    $r['confidence'],
                    $r['confirmations'],
                    $r['summary'],
                    $r['source'],
                    $r['lon'],
                    $r['lat'],
                    $expiresAt,
                ]
            );
        }
    }
}
