<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry per vehicle → zone assignment change: who, how (manual UI vs Excel
 * import), when, and the before/after zone names. See the create-migration.
 */
class VehicleZoneChangelog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'vehicle_id',
        'plate_no',
        'old_zones',
        'new_zones',
        'source',
        'activity_name',
        'user_id',
        'ip_address',
        'changed_at',
    ];

    protected $casts = [
        'old_zones'  => 'array',
        'new_zones'  => 'array',
        'changed_at' => 'datetime',
    ];

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /**
     * Record a vehicle→zone assignment change (skips no-op changes).
     * `$source`: manual | import | activity | system.
     */
    public static function record(Vehicle $vehicle, array $old, array $new, string $source, ?int $userId = null, ?string $ip = null, ?string $activityName = null): void
    {
        sort($old);
        sort($new);
        if ($old === $new) {
            return;
        }

        static::create([
            'vehicle_id' => $vehicle->id,
            'plate_no'   => $vehicle->plate_no,
            'old_zones'  => $old,
            'new_zones'  => $new,
            'source'     => $source,
            'activity_name' => $activityName,
            'user_id'    => $userId,
            'ip_address' => $ip,
            'changed_at' => now(),
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
