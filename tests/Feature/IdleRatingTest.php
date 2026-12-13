<?php

namespace Tests\Feature;

use App\Services\IdleRatingService;
use Tests\TestCase;

/**
 * The point of this service is that a single fleet-wide cut-off mislabels half
 * the fleet, so these cases are deliberately the SAME idle percentage judged
 * against different machines.
 *
 * Bands are passed in rather than read from the database: the test connection
 * is sqlite and the real schema is PostGIS-specific. The values mirror
 * IdleBandSeeder, which derived them from the client's own manual report.
 */
class IdleRatingTest extends TestCase
{
    private function svc(): IdleRatingService
    {
        return new IdleRatingService([
            'DUMP_TRUCK'  => ['normal_max' => 25.0, 'medium_max' => 37.0, 'high_max' => 60.0],
            'EXCAVATOR'   => ['normal_max' => 25.0, 'medium_max' => 50.0, 'high_max' => 75.0],
            'TOWER_LIGHT' => ['normal_max' => 25.0, 'medium_max' => 99.5, 'high_max' => 99.5],
        ], ['normal_max' => 25.0, 'medium_max' => 50.0, 'high_max' => 75.0]);
    }

    public function test_the_same_idle_share_is_rated_differently_per_machine(): void
    {
        $svc = $this->svc();

        // 62% idle: waste for a truck that should be driving, ordinary work
        // for an excavator that digs standing still, irrelevant for a
        // generator whose job is to run.
        $this->assertSame(IdleRatingService::VERY_HIGH, $svc->rate('DUMP_TRUCK', 62.0));
        $this->assertSame(IdleRatingService::HIGH,      $svc->rate('EXCAVATOR', 62.0));
        $this->assertSame(IdleRatingService::MEDIUM,    $svc->rate('TOWER_LIGHT', 62.0));
    }

    public function test_a_tower_light_is_not_flagged_for_doing_its_job(): void
    {
        $svc = $this->svc();

        $this->assertSame(IdleRatingService::MEDIUM,    $svc->rate('TOWER_LIGHT', 99.0));
        $this->assertSame(IdleRatingService::VERY_HIGH, $svc->rate('TOWER_LIGHT', 100.0));
    }

    public function test_band_boundaries_belong_to_the_lower_band(): void
    {
        $svc = $this->svc();

        $this->assertSame(IdleRatingService::NORMAL,    $svc->rate('DUMP_TRUCK', 25.0));
        $this->assertSame(IdleRatingService::MEDIUM,    $svc->rate('DUMP_TRUCK', 25.1));
        $this->assertSame(IdleRatingService::HIGH,      $svc->rate('DUMP_TRUCK', 60.0));
        $this->assertSame(IdleRatingService::VERY_HIGH, $svc->rate('DUMP_TRUCK', 60.1));
    }

    public function test_a_type_with_no_band_falls_back_to_the_global_one(): void
    {
        $svc = $this->svc();

        $this->assertSame(IdleRatingService::MEDIUM, $svc->rate('NOT_A_REAL_TYPE', 40.0));
        $this->assertSame(IdleRatingService::MEDIUM, $svc->rate(null, 40.0));
        $this->assertSame(IdleRatingService::MEDIUM, $svc->rate('dump_truck', 30.0)); // case-insensitive
    }

    public function test_no_engine_time_is_unrated_rather_than_normal(): void
    {
        // A unit nobody switched on has no idle share to judge. Rating it
        // "Normal" would read as a clean bill of health.
        $this->assertNull($this->svc()->rate('DUMP_TRUCK', null));
    }
}
