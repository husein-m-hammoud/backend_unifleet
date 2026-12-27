<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Snapshot of the activity behind a `source = 'activity'` zone change, so the
 * Assignment history keeps naming it after the activity is renamed or deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicle_zone_changelogs', function (Blueprint $table) {
            $table->string('activity_name')->nullable()->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('vehicle_zone_changelogs', function (Blueprint $table) {
            $table->dropColumn('activity_name');
        });
    }
};
