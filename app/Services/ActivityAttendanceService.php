<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\Alert;
use App\Models\Setting;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * End-of-day check: every vehicle on an activity that never entered the
 * activity's zone during the day gets an `activity_no_show` alert.
 *
 * Window per vehicle: from the start of the local day (or from when it was put
 * on the activity, if later) until the `activity_day_end` time.
 *
 * "Was it in the zone?" is answered from the GPS fixes in that window PLUS the
 * last fix before it: the poller only stores a fix when the tracker sends a
 * new one, so a vehicle parked inside the zone all day may have no fix at all
 * in the window — its last known position is what says it was there.
 *
 * Skipped (not alerted): vehicles in breakdown / maintenance, vehicles added
 * to the activity after the day ended, and activities whose zone has no map
 * boundary (nothing to check against).
 */
class ActivityAttendanceService
{
    public const TZ = 'Asia/Riyadh';
    public const TYPE = 'activity_no_show';

    /** Day-end time as [hour, minute], from the setting, falling back to 18:00. */
    public static function dayEnd(): array
    {
        $raw = (string) Setting::get('activity_day_end', '18:00');

        return preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($raw), $m) ? [(int) $m[1], (int) $m[2]] : [18, 0];
    }

    /**
     * Check one local day.
     *
     * @return array{day: string, vehicles_checked: int, alerts_raised: int, present: int, skipped: array<string, int>, alerts: array<int, array>}
     */
    public function check(CarbonImmutable $day): array
    {
        [$h, $m] = self::dayEnd();
        $dayStart = $day->setTimezone(self::TZ)->startOfDay();
        $dayEnd   = $dayStart->setTime($h, $m);
        $locator  = new ZoneLocator();

        $result = [
            'day' => $dayStart->toDateString(), 'vehicles_checked' => 0, 'alerts_raised' => 0, 'present' => 0,
            'skipped' => ['out_of_service' => 0, 'added_after_day_end' => 0, 'zone_without_boundary' => 0, 'already_alerted' => 0],
            'alerts' => [],
        ];

        $activities = Activity::with(['zone', 'vehicles' => fn ($q) => $q->withPivot('created_at')])->get();

        foreach ($activities as $activity) {
            if (! $activity->zone || ! $locator->hasBoundary($activity->zone_id)) {
                $result['skipped']['zone_without_boundary'] += $activity->vehicles->count();
                continue;
            }

            foreach ($activity->vehicles as $vehicle) {
                if ($vehicle->isOutOfService()) {
                    $result['skipped']['out_of_service']++;
                    continue;
                }

                $addedAt = Carbon::parse($vehicle->pivot->created_at, 'UTC');
                if ($addedAt->gte($dayEnd)) {
                    $result['skipped']['added_after_day_end']++;
                    continue;
                }

                $result['vehicles_checked']++;
                $from = $addedAt->gt($dayStart) ? $addedAt->copy() : $dayStart->toMutable();

                $visit = $this->wasInZone($vehicle->id, $activity->zone_id, $from, $dayEnd->toMutable(), $locator);
                if ($visit['present']) {
                    $result['present']++;
                    continue;
                }

                // One alert per vehicle + activity + day, even if re-run.
                $exists = Alert::where('type', self::TYPE)
                    ->where('vehicle_id', $vehicle->id)
                    ->where('meta->activity_id', $activity->id)
                    ->where('meta->date', $result['day'])
                    ->exists();
                if ($exists) {
                    $result['skipped']['already_alerted']++;
                    continue;
                }

                $alert = Alert::create([
                    'vehicle_id'   => $vehicle->id,
                    'driver_id'    => $vehicle->current_driver_id,
                    'type'         => self::TYPE,
                    'triggered_at' => now(),
                    'meta'         => [
                        'activity_id'   => $activity->id,
                        'activity_name' => $activity->name,
                        'zone_id'       => $activity->zone_id,
                        'zone_name'     => $activity->zone->name,
                        'date'          => $result['day'],
                        'window_from'   => $from->copy()->utc()->toIso8601String(),
                        'day_end'       => sprintf('%02d:%02d', $h, $m),
                        // no_data = the tracker sent nothing all day (likely off);
                        // elsewhere = it was working, just never in the zone.
                        'reason'        => $visit['fixes_in_window'] > 0 ? 'elsewhere' : 'no_data',
                        'fixes_in_day'  => $visit['fixes_in_window'],
                        'last_position' => $visit['last'],
                        'lat'           => $visit['last']['lat'] ?? null,
                        'lon'           => $visit['last']['lon'] ?? null,
                    ],
                ]);
                $result['alerts_raised']++;
                $result['alerts'][] = ['alert_id' => $alert->id, 'vehicle_id' => $vehicle->id, 'plate_no' => $vehicle->plate_no, 'activity' => $activity->name];
            }
        }

        return $result;
    }

    /** @return array{present: bool, fixes_in_window: int, last: ?array{time: string, lat: float, lon: float}} */
    public function wasInZone(int $vehicleId, int $zoneId, Carbon $from, Carbon $to, ZoneLocator $locator): array
    {
        $before = DB::table('vehicle_positions')
            ->where('vehicle_id', $vehicleId)->where('lat', '!=', 0)
            ->where('time', '<', $from)
            ->orderByDesc('time')->first(['time', 'lat', 'lon']);

        $inWindow = DB::table('vehicle_positions')
            ->where('vehicle_id', $vehicleId)->where('lat', '!=', 0)
            ->whereBetween('time', [$from, $to])
            ->orderBy('time')->get(['time', 'lat', 'lon']);

        $present = false;
        foreach (($before ? collect([$before]) : collect())->concat($inWindow) as $fix) {
            if ($locator->isInZone((float) $fix->lat, (float) $fix->lon, $zoneId)) {
                $present = true;
                break;
            }
        }

        $lastFix = $inWindow->last() ?? $before;

        return [
            'present'         => $present,
            'fixes_in_window' => $inWindow->count(),
            'last'            => $lastFix ? [
                'time' => Carbon::parse($lastFix->time)->utc()->toIso8601String(),
                'lat'  => (float) $lastFix->lat,
                'lon'  => (float) $lastFix->lon,
            ] : null,
        ];
    }
}
