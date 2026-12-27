<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Vehicle did not come to its activity today" alert (Unimac IT, 2026-12-27).
 *
 * - Setting `activity_day_end` (HH:MM, Asia/Riyadh, default 18:00): when the
 *   work day ends and the check runs. Every day, no days off.
 *   Created here, not only in SettingsSeeder, because a deploy runs
 *   `migrate` but not the seeders.
 * - `activity_attendance_checks`: one row per checked day, so the check runs
 *   exactly once per day however often the scheduler calls it, and records
 *   what it found.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_attendance_checks', function (Blueprint $table) {
            $table->id();
            $table->date('day')->unique();           // local (Riyadh) date
            $table->timestamp('checked_at');
            $table->integer('vehicles_checked')->default(0);
            $table->integer('alerts_raised')->default(0);
            $table->json('summary')->nullable();     // skipped counts etc.
        });

        if (! DB::table('settings')->where('key', 'activity_day_end')->exists()) {
            DB::table('settings')->insert([
                'key'         => 'activity_day_end',
                'value'       => '18:00',
                'type'        => 'string',
                'label'       => 'Activity Day Ends At',
                'description' => 'Time (HH:MM, Riyadh) the work day ends. At this time every vehicle on an activity that did not enter its activity zone today gets a "Did not arrive at activity" alert.',
                'group'       => 'alerts',
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_attendance_checks');
        DB::table('settings')->where('key', 'activity_day_end')->delete();
    }
};
