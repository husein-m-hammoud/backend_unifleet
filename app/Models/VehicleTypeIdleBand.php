<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Per-vehicle-type idle rating bands, as a percentage of engine-on time.
 *
 * ⚠️ Different thing from VehicleTypeIdleThreshold, despite the similar name.
 * That one is MINUTES and fires the live alert; this one is a PERCENTAGE and
 * labels a vehicle over a reporting period. Both exist on purpose.
 */
class VehicleTypeIdleBand extends Model
{
    protected $fillable = ['type', 'normal_max', 'medium_max', 'high_max'];

    protected $casts = [
        'normal_max' => 'float',
        'medium_max' => 'float',
        'high_max'   => 'float',
    ];
}
