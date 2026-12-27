<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A named job working in one zone with a set of vehicles. Assigning a vehicle
 * replaces its zone assignment with this zone — see ActivityController and the
 * create-migration.
 */
class Activity extends Model
{
    protected $fillable = [
        'name',
        'zone_id',
        'notes',
        'created_by',
    ];

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    public function vehicles(): BelongsToMany
    {
        return $this->belongsToMany(Vehicle::class, 'activity_vehicle')->withTimestamps();
    }

    /**
     * A manual / import zone edit that no longer includes a vehicle's activity
     * zone takes the vehicle off that activity, so the activity never claims a
     * vehicle that is not allowed in its zone.
     */
    public static function releaseVehicleIfZoneDropped(int $vehicleId, array $zoneIds): void
    {
        $activityIds = static::whereNotIn('zone_id', $zoneIds ?: [0])->pluck('id');
        if ($activityIds->isEmpty()) {
            return;
        }
        \Illuminate\Support\Facades\DB::table('activity_vehicle')
            ->where('vehicle_id', $vehicleId)
            ->whereIn('activity_id', $activityIds)
            ->delete();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
