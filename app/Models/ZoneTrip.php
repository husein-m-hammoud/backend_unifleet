<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A planned zone-to-zone trip. Not the provider {@see Trip}. Lifecycle in the
 * create-migration; tracking in {@see \App\Services\ZoneTripTracker}.
 */
class ZoneTrip extends Model
{
    public const IN_PROGRESS = 'in_progress';
    public const ARRIVED     = 'arrived';
    public const CANCELLED   = 'cancelled';

    protected $fillable = [
        'vehicle_id',
        'from_zone_id',
        'to_zone_id',
        'status',
        'notes',
        'start_lat',
        'start_lon',
        'started_at',
        'departed_at',
        'arrived_at',
        'arrival_lat',
        'arrival_lon',
        'cancelled_at',
        'cancelled_by',
        'created_by',
        'distance',
        'avg_speed',
        'max_speed',
        'driving_time',
        'idle_time',
        'fix_count',
        'last_lat',
        'last_lon',
        'stats_at',
    ];

    protected $casts = [
        'started_at'   => 'datetime',
        'departed_at'  => 'datetime',
        'arrived_at'   => 'datetime',
        'cancelled_at' => 'datetime',
        'stats_at'     => 'datetime',
        'distance'     => 'float',
        'avg_speed'    => 'float',
        'max_speed'    => 'float',
        'driving_time' => 'integer',
        'idle_time'    => 'integer',
        'fix_count'    => 'integer',
    ];

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::IN_PROGRESS);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function fromZone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'from_zone_id');
    }

    public function toZone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'to_zone_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
