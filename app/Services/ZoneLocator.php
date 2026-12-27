<?php

namespace App\Services;

use App\Models\Geofence;

/**
 * "Which canonical zone(s) is this point inside?", answered from the active
 * provider geofence polygons that roll up into each zone (`geofences.zone_id`).
 * A zone can merge several polygons (same name in two providers); a point
 * inside ANY of them is inside the zone.
 *
 * Loads the polygons once per instance — build one per request / poll cycle.
 */
class ZoneLocator
{
    /** @var array<int, array<int, array<int, array{lat: float, lon: float}>>> zone_id => list of polygons */
    private array $polygons = [];

    public function __construct()
    {
        $fences = Geofence::active()->whereNotNull('zone_id')->get(['zone_id', 'points_json']);

        foreach ($fences as $fence) {
            $points = is_array($fence->points_json) ? $fence->points_json : json_decode((string) $fence->points_json, true);
            if (is_array($points) && count($points) >= 3) {
                $this->polygons[$fence->zone_id][] = $points;
            }
        }
    }

    /** Does this zone have at least one usable polygon? */
    public function hasBoundary(int $zoneId): bool
    {
        return ! empty($this->polygons[$zoneId]);
    }

    public function isInZone(float $lat, float $lon, int $zoneId): bool
    {
        foreach ($this->polygons[$zoneId] ?? [] as $points) {
            if (self::pointInPolygon($lat, $lon, $points)) {
                return true;
            }
        }

        return false;
    }

    /** @return int[] ids of every zone containing the point */
    public function zoneIdsAt(float $lat, float $lon): array
    {
        $ids = [];
        foreach (array_keys($this->polygons) as $zoneId) {
            if ($this->isInZone($lat, $lon, $zoneId)) {
                $ids[] = $zoneId;
            }
        }

        return $ids;
    }

    /**
     * Ray casting. Same algorithm as AlertEngineService::pointInPolygon so a
     * trip and an alert never disagree about whether a vehicle is inside.
     *
     * @param array<int, array{lat: float|string, lon: float|string}> $points
     */
    public static function pointInPolygon(float $lat, float $lon, array $points): bool
    {
        $n      = count($points);
        $inside = false;

        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            $xi = (float) $points[$i]['lat'];
            $yi = (float) $points[$i]['lon'];
            $xj = (float) $points[$j]['lat'];
            $yj = (float) $points[$j]['lon'];

            if ((($yi > $lon) !== ($yj > $lon)) && ($lat < ($xj - $xi) * ($lon - $yi) / ($yj - $yi) + $xi)) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }
}
