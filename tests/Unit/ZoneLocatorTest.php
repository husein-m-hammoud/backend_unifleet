<?php

namespace Tests\Unit;

use App\Services\ZoneLocator;
use PHPUnit\Framework\TestCase;

/**
 * The trip start rule ("vehicle must be in zone A") and arrival detection both
 * rest on this point-in-polygon check, so pin it on a real zone shape.
 */
class ZoneLocatorTest extends TestCase
{
    /** A plain rectangular zone. */
    private const SQUARE = [
        ['lat' => 24.00, 'lon' => 46.00],
        ['lat' => 24.00, 'lon' => 46.10],
        ['lat' => 24.10, 'lon' => 46.10],
        ['lat' => 24.10, 'lon' => 46.00],
    ];

    /** Concave "L" — the cut-out corner must read as outside. */
    private const L_SHAPE = [
        ['lat' => 0, 'lon' => 0],
        ['lat' => 0, 'lon' => 2],
        ['lat' => 1, 'lon' => 2],
        ['lat' => 1, 'lon' => 1],
        ['lat' => 2, 'lon' => 1],
        ['lat' => 2, 'lon' => 0],
    ];

    public function test_point_inside_and_outside_a_simple_zone(): void
    {
        $this->assertTrue(ZoneLocator::pointInPolygon(24.05, 46.05, self::SQUARE));
        $this->assertFalse(ZoneLocator::pointInPolygon(24.20, 46.05, self::SQUARE));
        $this->assertFalse(ZoneLocator::pointInPolygon(24.05, 45.90, self::SQUARE));
    }

    public function test_concave_zone_cut_out_is_outside(): void
    {
        $this->assertTrue(ZoneLocator::pointInPolygon(0.5, 1.5, self::L_SHAPE));  // in the bottom arm
        $this->assertTrue(ZoneLocator::pointInPolygon(1.5, 0.5, self::L_SHAPE));  // in the left arm
        $this->assertFalse(ZoneLocator::pointInPolygon(1.5, 1.5, self::L_SHAPE)); // the missing corner
    }

    public function test_string_coordinates_from_json_are_accepted(): void
    {
        $points = array_map(fn ($p) => ['lat' => (string) $p['lat'], 'lon' => (string) $p['lon']], self::SQUARE);

        $this->assertTrue(ZoneLocator::pointInPolygon(24.05, 46.05, $points));
    }
}
