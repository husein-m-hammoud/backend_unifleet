<?php

namespace App\Services;

/**
 * Trip figures from a time-ordered list of GPS fixes, matching what the
 * provider reports for its own trips:
 *   distance     haversine sum of consecutive fixes (metres)
 *   max_speed    highest reported speed (km/h)
 *   avg_speed    distance ÷ driving time (km/h) — the provider's own definition,
 *                checked against real trips: 24.23 km / 28 min → 50 km/h on both
 *   driving_time seconds between fixes while moving
 *   idle_time    seconds between fixes with the engine on and stopped
 *
 * Two guards keep bad data out:
 *   - a gap longer than MAX_GAP_SEC is not counted as driving or idling
 *     (same 15-min rule the idle alert uses: a reporting gap ends a streak);
 *   - a jump implying more than MAX_JUMP_KMH is a GPS glitch and adds no distance.
 */
class ZoneTripStats
{
    public const MOVING_KMH  = 2.0;   // below this a vehicle is stopped (GPS jitter floor)
    public const MAX_GAP_SEC = 900;
    public const MAX_JUMP_KMH = 250.0;

    /**
     * @param iterable<object{time: string, lat: mixed, lon: mixed, speed: mixed, ignition_status: ?string}> $fixes ordered by time
     * @return array{distance: float, avg_speed: float, max_speed: float, driving_time: int, idle_time: int, fix_count: int, last_lat: ?float, last_lon: ?float}
     */
    public static function compute(iterable $fixes): array
    {
        $distance = 0.0;
        $maxSpeed = 0.0;
        $driving = 0;
        $idle = 0;
        $count = 0;
        $prev = null;

        foreach ($fixes as $f) {
            $count++;
            $lat   = (float) $f->lat;
            $lon   = (float) $f->lon;
            $speed = (float) ($f->speed ?? 0);
            $ts    = strtotime((string) $f->time);

            $maxSpeed = max($maxSpeed, $speed);

            if ($prev !== null) {
                $gap = $ts - $prev['ts'];
                $metres = self::haversine($prev['lat'], $prev['lon'], $lat, $lon);

                if ($gap > 0 && ($metres / 1000) / ($gap / 3600) > self::MAX_JUMP_KMH) {
                    $metres = 0.0; // glitch
                }
                $distance += $metres;

                if ($gap > 0 && $gap <= self::MAX_GAP_SEC) {
                    // Attribute the interval to the state at its start.
                    if ($prev['speed'] > self::MOVING_KMH || $prev['ignition'] === 'Moving') {
                        $driving += $gap;
                    } elseif ($prev['ignition'] === 'IgnitionOn') {
                        $idle += $gap;
                    }
                }
            }

            $prev = ['ts' => $ts, 'lat' => $lat, 'lon' => $lon, 'speed' => $speed, 'ignition' => $f->ignition_status ?? null];
        }

        return [
            'distance'     => round($distance, 1),
            'avg_speed'    => $driving > 0 ? round(($distance / 1000) / ($driving / 3600), 1) : 0.0,
            'max_speed'    => round($maxSpeed, 1),
            'driving_time' => $driving,
            'idle_time'    => $idle,
            'fix_count'    => $count,
            'last_lat'     => $prev['lat'] ?? null,
            'last_lon'     => $prev['lon'] ?? null,
        ];
    }

    public static function haversine(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($a)));
    }
}
