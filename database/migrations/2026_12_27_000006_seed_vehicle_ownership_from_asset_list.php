<?php

use Database\Seeders\VehicleOwnershipSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * One-time data load: Owned / Rental for every vehicle found in Unimac IT's
 * asset list. A migration (not just a seeder) so it runs by itself on deploy
 * with `php artisan migrate`. Only fills empty values — see the seeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new VehicleOwnershipSeeder())->run();
    }

    public function down(): void
    {
        // Keep the data: ownership may have been edited since. Nothing to undo.
    }
};
