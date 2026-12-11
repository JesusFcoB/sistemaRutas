<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RouteEvaluateTest extends TestCase
{
    public function test_route_evaluate_requires_origin_and_destination(): void
    {
        $response = $this->postJson('/api/routes/evaluate', []);
        $response->assertStatus(422);
        $response->assertJson(['ok' => false]);
    }

    public function test_route_evaluate_returns_scored_routes_when_python_ok(): void
    {
        Http::fake([
            '*/internal/routes/score' => Http::response([
                'origin' => ['lat' => 20.67, 'lon' => -103.34],
                'destination' => ['lat' => 20.68, 'lon' => -103.35],
                'recommended_route_id' => 'osrm-1',
                'explanation' => 'Ruta recomendada: es la más rápida y con menor riesgo según reportes vigentes.',
                'routes' => [
                    [
                        'id' => 'osrm-1',
                        'provider' => 'osrm',
                        'geometry' => ['type' => 'LineString', 'coordinates' => [[-103.34, 20.67], [-103.35, 20.68]]],
                        'distance_m' => 1200,
                        'base_duration_sec' => 300,
                        'penalty_seconds' => 0,
                        'effective_duration_sec' => 300,
                        'incidents' => [],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/routes/evaluate', [
            'origin' => [20.67, -103.34],
            'destination' => [20.68, -103.35],
            'preferences' => ['avoid_potholes' => true],
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('ok', true);
        $response->assertJsonPath('recommended_route_id', 'osrm-1');
        $this->assertCount(1, $response->json('routes'));
    }
}
