<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-vehicle-type idle RATING bands, as a percentage of engine-on time.
     *
     * Not to be confused with `vehicle_type_idle_thresholds`, which is in
     * MINUTES and drives the live excessive-idling alert. This table answers a
     * different question: over a reporting period, what share of engine-on
     * time counts as too much idle *for this kind of machine*.
     *
     * A flat percentage is wrong, and that is the whole point of the table. A
     * tipper truck idling 62% is waste; an excavator idling 62% is digging; a
     * tower light idles ~100% because it is a generator and standing still
     * with the engine running is the job.
     *
     * Types with no row fall back to the global `idle_band_*` settings.
     */
    public function up(): void
    {
        Schema::create('vehicle_type_idle_bands', function (Blueprint $table) {
            $table->id();
            $table->string('type')->unique();
            // Upper bound of each band, as a percentage (0-100). Anything
            // above high_max is "Very High".
            //
            // Decimal, not integer: the boundary that matters most is a tower
            // light at 99.7% vs a flat 100%, and whole percents cannot express
            // it. It also lets an admin set something like 62.5%.
            $table->decimal('normal_max', 5, 2);
            $table->decimal('medium_max', 5, 2);
            $table->decimal('high_max', 5, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_type_idle_bands');
    }
};
