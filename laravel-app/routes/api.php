<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RouteController;

Route::get('/health', fn () => response()->json(['ok' => true, 'service' => 'laravel-api']));

Route::post('/reports', [ReportController::class, 'store']);
Route::get('/reports/active', [ReportController::class, 'active']);

Route::post('/routes/evaluate', [RouteController::class, 'evaluate']);
