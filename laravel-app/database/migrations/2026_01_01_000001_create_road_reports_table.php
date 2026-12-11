<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS postgis');
        DB::statement('CREATE EXTENSION IF NOT EXISTS pgcrypto');

        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS road_reports (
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
                source VARCHAR(32) NOT NULL DEFAULT 'manual',
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                expires_at TIMESTAMPTZ NOT NULL
            )
        SQL);

        DB::statement('CREATE INDEX IF NOT EXISTS idx_road_reports_geom ON road_reports USING GIST (geom)');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_road_reports_active ON road_reports (expires_at, category)');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS road_reports');
    }
};