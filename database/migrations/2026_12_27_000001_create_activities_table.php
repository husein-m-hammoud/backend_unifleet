<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Activities (requested by Unimac IT, meeting 2026-12-21): a named job that
 * works in ONE zone with a set of vehicles, e.g. "Road paving – Gate 3".
 *
 * Putting a vehicle on an activity REPLACES its zone assignment (`vehicle_zone`)
 * with the activity's zone, so the Zones page and the unauthorized-zone alert
 * follow the activity automatically. A vehicle is on at most one activity at a
 * time — enforced by the unique key on `activity_vehicle.vehicle_id`.
 *
 * No start/end dates by decision: an activity lasts until it is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('zone_id')->constrained('zones')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('activity_vehicle', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activity_id')->constrained('activities')->cascadeOnDelete();
            $table->foreignId('vehicle_id')->constrained('vehicles')->cascadeOnDelete();
            $table->timestamps();
            $table->unique('vehicle_id'); // one activity per vehicle
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_vehicle');
        Schema::dropIfExists('activities');
    }
};
