<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PythonGeoClient
{
    private string $baseUrl;
    private int $timeout;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.python_geo.url', env('PYTHON_SERVICE_URL', 'http://127.0.0.1:8000')), '/');
        $this->timeout = (int) config('services.python_geo.timeout', env('PYTHON_SERVICE_TIMEOUT', 10));
    }

    public function scoreRoutes(array $payload): array
    {
        $response = Http::timeout($this->timeout)
            ->acceptJson()
            ->post($this->baseUrl . '/internal/routes/score', $payload);

        if ($response->failed()) {
            Log::warning('Python scoreRoutes failed', ['status' => $response->status(), 'body' => $response->body()]);
            $response->throw();
        }

        return $response->json();
    }

    public function parseReport(string $text, ?float $lat = null, ?float $lon = null): array
    {
        $response = Http::timeout($this->timeout)
            ->acceptJson()
            ->post($this->baseUrl . '/internal/nlp/parse-report', [
                'text' => $text,
                'lat' => $lat,
                'lon' => $lon,
            ]);

        if ($response->failed()) {
            Log::warning('Python parseReport failed', ['status' => $response->status(), 'body' => $response->body()]);
            $response->throw();
        }

        return $response->json();
    }

    public function health(): array
    {
        try {
            $response = Http::timeout(3)->acceptJson()->get($this->baseUrl . '/health');
            return $response->json() ?? ['ok' => $response->successful()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}
