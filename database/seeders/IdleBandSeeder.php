<?php

namespace Database\Seeders;

use App\Models\VehicleTypeIdleBand;
use Illuminate\Database\Seeder;

/**
 * Default idle rating bands per vehicle type.
 *
 * These are not invented. They were derived from UNIMAC's own manual fleet
 * dashboard (1 Nov - 11 Dec 2026, 11,178 vehicle-days) by reading back the
 * idle percentage at which each equipment group was labelled, which produced
 * four clear families:
 *
 *   transport   25 / 37 / 60   trucks, tankers, loaders, bobcats - a vehicle
 *                              that should be driving
 *   earthwork   25 / 50 / 75   excavators, graders, rollers - work happens
 *                              stationary, so more idle is legitimate
 *   lifting     25 / 70 / 70   boom trucks, telehandlers, forklifts
 *   static      25 / 99.5 / 99.5  tower lights, cranes, trailers - only a flat
 *                              100%% is flagged; a generator standing still
 *                              with its engine running is doing its job
 *
 * Light vehicles (cars, pickups, vans) are absent from the client's report;
 * they are treated as transport, which is the stricter reading.
 *
 * firstOrCreate, so re-seeding never overwrites a value an admin has tuned.
 */
class IdleBandSeeder extends Seeder
{
    private const TRANSPORT = [25, 37, 60];
    private const EARTHWORK = [25, 50, 75];
    // Lifting and static have no "High" band in the source data: the label
    // jumps straight from Medium to Very High, so medium_max == high_max.
    private const LIFTING   = [25, 70, 70];
    private const STATIC_   = [25, 99.5, 99.5];

    public function run(): void
    {
        $map = [
            // Transport - should be moving
            'TRUCK' => self::TRANSPORT,  'DUMP_TRUCK' => self::TRANSPORT,
            'TANKER_TRUCK' => self::TRANSPORT, 'DYNA_TRUCK_SMALL' => self::TRANSPORT,
            'DYNA_TRUCK_BIG' => self::TRANSPORT, 'GALAB_TRUCK_BIG' => self::TRANSPORT,
            'SEMI_TRUCK' => self::TRANSPORT, 'WHEEL_LOADER' => self::TRANSPORT,
            'SKID_LOADER' => self::TRANSPORT,
            'PICK_UP' => self::TRANSPORT, 'SMALL_CAR' => self::TRANSPORT,
            'SUV' => self::TRANSPORT, 'VAN' => self::TRANSPORT,
            'MINIBUS' => self::TRANSPORT, 'BUS' => self::TRANSPORT,
            'GOLF_CART' => self::TRANSPORT,

            // Earthwork - the job is done standing still
            'EXCAVATOR' => self::EARTHWORK, 'ROAD_GRADER' => self::EARTHWORK,
            'COMPACTOR' => self::EARTHWORK, 'BACKHOE_LOADER' => self::EARTHWORK,
            'JCB' => self::EARTHWORK, 'BULLDOZER' => [25, 60, 95],

            // Lifting / handling
            'TELEHANDLER' => self::LIFTING, 'FORKLIFT' => self::LIFTING,
            'BLOCK_WINCH_TRUCK' => self::LIFTING,

            // Static / generator - idling IS the work
            'TOWER_LIGHT' => self::STATIC_, 'CRANE' => self::STATIC_,
            'TRAILER' => self::STATIC_,
        ];

        foreach ($map as $type => [$normal, $medium, $high]) {
            VehicleTypeIdleBand::firstOrCreate(
                ['type' => $type],
                ['normal_max' => $normal, 'medium_max' => $medium, 'high_max' => $high],
            );
        }
    }
}
