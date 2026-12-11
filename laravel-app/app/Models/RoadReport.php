<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class RoadReport extends Model
{
    use HasUuids;

    protected $table = 'road_reports';

    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'user_id',
        'category',
        'severity',
        'confidence',
        'confirmations',
        'summary',
        'source',
        'expires_at',
        // geom handled via raw SQL
    ];

    protected $casts = [
        'severity' => 'integer',
        'confidence' => 'float',
        'confirmations' => 'integer',
        'expires_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public const CATEGORIES = [
        'pothole',
        'flood',
        'road_closure',
        'insecurity',
        'poor_lighting',
        'heavy_traffic',
    ];

    public const DEFAULT_TTL_HOURS = [
        'pothole' => 168,
        'flood' => 48,
        'road_closure' => 72,
        'insecurity' => 720,
        'poor_lighting' => 720,
        'heavy_traffic' => 2,
    ];
}
