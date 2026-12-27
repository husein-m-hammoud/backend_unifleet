<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Who changed a vehicle detail (plate / door no / ownership / status), when, old → new. */
class VehicleDetailChangelog extends Model
{
    public $timestamps = false;

    protected $fillable = ['vehicle_id', 'field', 'old_value', 'new_value', 'source', 'note', 'user_id', 'changed_at'];

    protected $casts = ['changed_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
