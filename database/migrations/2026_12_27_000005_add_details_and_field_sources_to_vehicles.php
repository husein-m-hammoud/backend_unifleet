<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vehicle details the provider API does not give us (checked live 2026-12-21:
 * no door/fleet number, no ownership, no breakdown/maintenance status).
 * Requested by Unimac IT, meeting 2026-12-21.
 *
 *  - vehicles.door_number         internal fleet / door number (e.g. TH-952)
 *  - vehicles.ownership           owned | rental
 *  - vehicles.operational_status  working | breakdown | maintenance
 *  - vehicles.api_values          last raw values the API sent for the managed
 *                                 fields, so the UI can show "API says …"
 *
 * vehicle_field_sources: for each managed field, where its value comes from.
 *   source = api      → the poller writes the API value (read-only in the UI)
 *   source = unifleet → the value is edited in UNIFLEET; the poller never
 *                       overwrites it
 *   api_key           → the key in vehicle/list-info to read when source = api
 *                       (so when the provider adds e.g. "fleetNo" it is a
 *                       settings change, not a code change)
 *
 * vehicle_detail_changelogs: who changed which detail, when, old → new.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('door_number')->nullable()->index();
            $table->string('ownership')->nullable();                     // owned | rental
            $table->string('operational_status')->default('working');   // working | breakdown | maintenance
            $table->string('status_note', 500)->nullable();
            $table->timestamp('operational_status_changed_at')->nullable();
            $table->json('api_values')->nullable();
        });

        Schema::create('vehicle_field_sources', function (Blueprint $table) {
            $table->id();
            $table->string('field')->unique();
            $table->string('source')->default('unifleet'); // api | unifleet
            $table->string('api_key')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        $now = now();
        DB::table('vehicle_field_sources')->insert([
            // Plate keeps today's behaviour: it comes from the API.
            ['field' => 'plate_no',           'source' => 'api',      'api_key' => 'plateNo', 'created_at' => $now, 'updated_at' => $now],
            ['field' => 'door_number',        'source' => 'unifleet', 'api_key' => null,      'created_at' => $now, 'updated_at' => $now],
            ['field' => 'ownership',          'source' => 'unifleet', 'api_key' => null,      'created_at' => $now, 'updated_at' => $now],
            ['field' => 'operational_status', 'source' => 'unifleet', 'api_key' => null,      'created_at' => $now, 'updated_at' => $now],
        ]);

        Schema::create('vehicle_detail_changelogs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
            $table->string('field');
            $table->string('old_value', 500)->nullable();
            $table->string('new_value', 500)->nullable();
            $table->string('source');        // manual | api | import
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('changed_at')->useCurrent();
            $table->index(['vehicle_id', 'changed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_detail_changelogs');
        Schema::dropIfExists('vehicle_field_sources');
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn(['door_number', 'ownership', 'operational_status', 'status_note', 'operational_status_changed_at', 'api_values']);
        });
    }
};
