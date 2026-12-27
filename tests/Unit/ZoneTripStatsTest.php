<?php

namespace Tests\Unit;

use App\Services\ZoneTripStats;
use PHPUnit\Framework\TestCase;

class ZoneTripStatsTest extends TestCase
{
    private function fix(string $time, float $lat, float $lon, float $speed, ?string $ign = 'Moving'): object
    {
        return (object) ['time' => $time, 'lat' => $lat, 'lon' => $lon, 'speed' => $speed, 'ignition_status' => $ign];
    }

    public function test_distance_speeds_and_times(): void
    {
        // 0.01° of latitude ≈ 1112 m. Two 1-minute moving legs, then 2 min idling.
        $s = ZoneTripStats::compute([
            $this->fix('2026-12-27 10:00:00', 24.00, 46.00, 60),
            $this->fix('2026-12-27 10:01:00', 24.01, 46.00, 70),
            $this->fix('2026-12-27 10:02:00', 24.02, 46.00, 0, 'IgnitionOn'),
            $this->fix('2026-12-27 10:04:00', 24.02, 46.00, 0, 'IgnitionOn'),
        ]);

        $this->assertEqualsWithDelta(2224, $s['distance'], 5);
        $this->assertSame(70.0, $s['max_speed']);
        // distance ÷ driving time, like the provider: 2.224 km in 2 min ≈ 66.7 km/h
        $this->assertEqualsWithDelta(66.7, $s['avg_speed'], 0.2);
        $this->assertSame(120, $s['driving_time']);
        $this->assertSame(120, $s['idle_time']);
        $this->assertSame(4, $s['fix_count']);
        $this->assertSame(24.02, $s['last_lat']);
    }

    public function test_long_gap_is_not_driving_and_glitch_adds_no_distance(): void
    {
        $s = ZoneTripStats::compute([
            $this->fix('2026-12-27 10:00:00', 24.00, 46.00, 50),
            // 1 h silence: not counted as driving time.
            $this->fix('2026-12-27 11:00:00', 24.01, 46.00, 50),
            // 1° (~111 km) in 10 s = impossible jump → ignored.
            $this->fix('2026-12-27 11:00:10', 25.01, 46.00, 50),
        ]);

        $this->assertSame(10, $s['driving_time']);
        $this->assertEqualsWithDelta(1112, $s['distance'], 5);
    }

    public function test_no_fixes(): void
    {
        $s = ZoneTripStats::compute([]);

        $this->assertSame(0.0, $s['distance']);
        $this->assertSame(0, $s['fix_count']);
        $this->assertNull($s['last_lat']);
    }
}
