<?php

namespace App\Services;

use App\Models\ZoneTrip;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Advances open zone trips from the vehicles' GPS fixes. Called by the poller
 * after new live positions are stored (same hook as the alert engine).
 *
 * It walks EVERY fix since the trip started, not just the latest one, so a
 * vehicle that crosses into zone B and out again between two polls (or while
 * the poller was briefly down and positions were backfilled) still counts as
 * arrived, and the departure time is the real first fix outside zone A.
 *
 *   departed_at = first fix after creation that is outside zone A
 *   arrived_at  = first fix after creation that is inside zone B
 */
class ZoneTripTracker
{
    /** Safety cap per trip per run; a trip is hours long, fixes are ~30 s apart. */
    private const MAX_FIXES = 20000;

    /**
     * @param int[]|null $vehicleIds only trips of these vehicles (null = all open trips)
     * @return array{checked: int, departed: int, arrived: int}
     */
    public function track(?array $vehicleIds = null): array
    {
        $result = ['checked' => 0, 'departed' => 0, 'arrived' => 0];

        $trips = ZoneTrip::open()
            ->when($vehicleIds !== null, fn ($q) => $q->whereIn('vehicle_id', $vehicleIds ?: [0]))
            ->get();

        if ($trips->isEmpty()) {
            return $result;
        }

        $locator = new ZoneLocator();

        foreach ($trips as $trip) {
            $result['checked']++;
            $outcome = $this->advance($trip, $locator);
            if ($outcome['departed']) {
                $result['departed']++;
            }
            if ($outcome['arrived']) {
                $result['arrived']++;
            }
        }

        return $result;
    }

    /** @return array{departed: bool, arrived: bool} */
    private function advance(ZoneTrip $trip, ZoneLocator $locator): array
    {
        $departedNow = false;
        $arrived = false;

        // Re-scan from the start each time: departure and arrival must both be
        // the FIRST qualifying fix, and an open trip's history is small.
        $fixes = $this->fixes($trip, null);
        $window = [];

        foreach ($fixes as $fix) {
            $window[] = $fix;
            $lat = (float) $fix->lat;
            $lon = (float) $fix->lon;
            $at  = Carbon::parse($fix->time)->utc();

            if ($trip->departed_at === null && ! $locator->isInZone($lat, $lon, $trip->from_zone_id)) {
                $trip->departed_at = $at;
                $departedNow = true;
            }

            if ($locator->isInZone($lat, $lon, $trip->to_zone_id)) {
                $trip->status      = ZoneTrip::ARRIVED;
                $trip->arrived_at  = $at;
                $trip->arrival_lat = $lat;
                $trip->arrival_lon = $lon;
                // Zones that touch: the vehicle may enter B without a fix
                // outside A. Then it left A at the moment it reached B.
                $trip->departed_at ??= $at;
                $arrived = true;
                break; // figures stop at arrival
            }
        }

        $this->applyStats($trip, $window);
        $trip->save();

        return ['departed' => $departedNow, 'arrived' => $arrived];
    }

    /**
     * Recompute the figures for a trip over its window (created → arrived /
     * cancelled / now). Used when a trip is cancelled, so its numbers freeze at
     * the cancel time.
     */
    public function refreshStats(ZoneTrip $trip): void
    {
        $until = $trip->arrived_at ?? $trip->cancelled_at;
        $this->applyStats($trip, $this->fixes($trip, $until)->all());
        $trip->save();
    }

    private function fixes(ZoneTrip $trip, ?Carbon $until)
    {
        return DB::table('vehicle_positions')
            ->where('vehicle_id', $trip->vehicle_id)
            ->where('lat', '!=', 0)
            ->where('time', '>', $trip->started_at)
            ->when($until, fn ($q) => $q->where('time', '<=', $until))
            ->orderBy('time')
            ->limit(self::MAX_FIXES)
            ->get(['time', 'lat', 'lon', 'speed', 'ignition_status']);
    }

    private function applyStats(ZoneTrip $trip, array $fixes): void
    {
        $s = ZoneTripStats::compute($fixes);
        $trip->fill([
            'distance'     => $s['distance'],
            'avg_speed'    => $s['avg_speed'],
            'max_speed'    => $s['max_speed'],
            'driving_time' => $s['driving_time'],
            'idle_time'    => $s['idle_time'],
            'fix_count'    => $s['fix_count'],
            'last_lat'     => $s['last_lat'],
            'last_lon'     => $s['last_lon'],
            'stats_at'     => now(),
        ]);
    }
}
