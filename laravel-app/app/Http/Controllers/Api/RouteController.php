<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PythonGeoClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

class RouteController extends Controller
{
    public function evaluate(Request $request, PythonGeoClient $client)
    {
        $validator = Validator::make($request->all(), [
            'origin' => ['required', 'array', 'size:2'],
            'origin.0' => ['required', 'numeric', 'between:-90,90'],  // lat
            'origin.1' => ['required', 'numeric', 'between:-180,180'], // lon
            'destination' => ['required', 'array', 'size:2'],
            'destination.0' => ['required', 'numeric', 'between:-90,90'],
            'destination.1' => ['required', 'numeric', 'between:-180,180'],
            'alternatives' => ['nullable', 'integer', 'between:1,5'],
            'preferences' => ['nullable', 'array'],
            'preferences.avoid_potholes' => ['nullable', 'boolean'],
            'preferences.avoid_floods' => ['nullable', 'boolean'],
            'preferences.avoid_closures' => ['nullable', 'boolean'],
            'preferences.night_mode' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            return response()->json(['ok' => false, 'errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();
        $payload = [
            'origin' => [(float) $data['origin'][0], (float) $data['origin'][1]],
            'destination' => [(float) $data['destination'][0], (float) $data['destination'][1]],
            'alternatives' => (int) ($data['alternatives'] ?? 3),
            'preferences' => array_merge([
                'avoid_potholes' => true,
                'avoid_floods' => true,
                'avoid_closures' => true,
                'night_mode' => false,
            ], $data['preferences'] ?? []),
        ];

        // Short cache to avoid hammering router+DB for identical requests (cost/latency).
        $cacheKey = 'route_eval:' . md5(json_encode($payload));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            $cached['cached'] = true;
            return response()->json($cached);
        }

        try {
            $result = $client->scoreRoutes($payload);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => 'Route evaluation failed.',
                'error' => $e->getMessage(),
            ], 502);
        }

        $result['ok'] = true;
        $result['cached'] = false;
        Cache::put($cacheKey, $result, now()->addSeconds(45));

        return response()->json($result);
    }
}
