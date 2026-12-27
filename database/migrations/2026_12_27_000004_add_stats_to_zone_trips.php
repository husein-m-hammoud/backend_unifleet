<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Same figures the provider `trips` rows carry (distance m, avg/max km/h,
 * driving/idle seconds), computed by us from vehicle_positions over the trip
 * window (created → arrived / cancelled / now). Refreshed by the tracker while
 * the trip is open, frozen when it ends.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zone_trips', function (Blueprint $table) {
            $table->double('distance')->default(0);      // metres, like trips.distance
            $table->double('avg_speed')->default(0);     // km/h while moving
            $table->double('max_speed')->default(0);     // km/h
            $table->integer('driving_time')->default(0); // seconds moving
            $table->integer('idle_time')->default(0);    // seconds engine on, stopped
            $table->integer('fix_count')->default(0);    // GPS points the figures came from
            $table->decimal('last_lat', 10, 7)->nullable(); // latest fix in the window (B marker while open)
            $table->decimal('last_lon', 10, 7)->nullable();
            $table->timestamp('stats_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('zone_trips', function (Blueprint $table) {
            $table->dropColumn(['distance', 'avg_speed', 'max_speed', 'driving_time', 'idle_time', 'fix_count', 'last_lat', 'last_lon', 'stats_at']);
        });
    }
};
