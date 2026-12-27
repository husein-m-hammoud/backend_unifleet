<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Planned zone-to-zone trips (Unimac IT, meeting 2026-12-21). NOT the provider
 * `trips` table (that one mirrors Safee's ignition-to-ignition journeys).
 *
 * A user dispatches a vehicle from zone A to zone B. Creation is refused unless
 * the vehicle's latest fix is inside zone A. The poller then tracks it:
 *   in_progress ── first fix outside A ──► departed_at set ("on the way")
 *               ── first fix inside B  ──► arrived (arrived_at, duration)
 *   in_progress ── user cancels ─────────► cancelled
 * One open (in_progress) trip per vehicle at a time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zone_trips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained('vehicles')->cascadeOnDelete();
            $table->foreignId('from_zone_id')->constrained('zones')->restrictOnDelete();
            $table->foreignId('to_zone_id')->constrained('zones')->restrictOnDelete();
            $table->string('status')->default('in_progress'); // in_progress | arrived | cancelled
            $table->text('notes')->nullable();

            // Where the vehicle was when the trip was created (proof it was in A).
            $table->decimal('start_lat', 10, 7)->nullable();
            $table->decimal('start_lon', 10, 7)->nullable();
            $table->timestamp('started_at');

            $table->timestamp('departed_at')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->decimal('arrival_lat', 10, 7)->nullable();
            $table->decimal('arrival_lon', 10, 7)->nullable();

            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'vehicle_id']);
            $table->index('started_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zone_trips');
    }
};
