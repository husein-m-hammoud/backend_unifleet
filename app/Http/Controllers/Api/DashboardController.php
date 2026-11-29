<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\VehiclePosition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class DashboardController extends Controller
{
    /**
     * GET /api/dashboard
     * Summary stats for the user's fleet — used by the main dashboard page.
     */
    public function index(Request $request): JsonResponse
    {
        $user       = $request->user();
        $vehicleIds = $user->vehicleQuery()->pluck('id');
        $today      = Carbon::today();

        // Live status counts — one row per vehicle (latest valid GPS), done at DB level
        $latestPositions = VehiclePosition::whereIn('vehicle_id', $vehicleIds)
            ->where('lat', '!=', 0)
            ->select(\DB::raw('DISTINCT ON (vehicle_id) vehicle_id'), 'ignition_status', 'speed', 'time')
            ->orderBy('vehicle_id')
            ->orderByDesc('time')
            ->get();

        // A vehicle whose newest fix is older than this has a dead/offline tracker —
        // its last speed/ignition reading is stale, so it's "No signal", not live.
        // Admin-configurable (hours) via `no_signal_threshold_hours`; keep the
        // frontend (src/lib/api.ts) and AlertEngineService in sync with this.
        $noSignalMin = max(5, (int) round(((float) \App\Models\Setting::get('no_signal_threshold_hours', 24)) * 60));
        $staleBefore = now()->subMinutes($noSignalMin);
        $live        = $latestPositions->filter(fn ($p) => $p->time && $p->time->gt($staleBefore));

        $noSignalCount = $latestPositions->count() - $live->count();

        // Speed alone cannot tell Moving from Towing: a towed vehicle carries
        // speed with the engine off. Classify on ignition first, exactly as
        // movementStateOf() does in the frontend (src/lib/api.ts) - the two must
        // agree or the dashboard tiles will contradict the map.
        $states        = $live->map(fn ($p) => self::movementState((float) $p->speed, $p->ignition_status));
        $movingCount   = $states->filter(fn ($st) => $st === 'moving')->count();
        $towingCount   = $states->filter(fn ($st) => $st === 'towing')->count();
        $idlingCount   = $states->filter(fn ($st) => $st === 'idle')->count();
        $parkedCount   = $states->filter(fn ($st) => $st === 'parked')->count();

        // Today's trips
        $todayTrips = Trip::whereIn('vehicle_id', $vehicleIds)
            ->where('start_time', '>=', $today)
            ->count();

        $todayDistance = Trip::whereIn('vehicle_id', $vehicleIds)
            ->where('start_time', '>=', $today)
            ->sum('distance'); // meters

        // Recent unresolved alerts
        $openAlerts = Alert::whereIn('vehicle_id', $vehicleIds)
            ->whereNull('resolved_at')
            ->count();

        // Active vs disabled vehicles
        $activeVehicles   = $user->vehicleQuery()->where('status', 'active')->count();
        $disabledVehicles = $user->vehicleQuery()->where('status', 'disabled')->count();

        return response()->json([
            'vehicles' => [
                'total'    => $vehicleIds->count(),
                'active'   => $activeVehicles,
                'disabled' => $disabledVehicles,
                'moving'    => $movingCount,
                'towing'    => $towingCount,
                'idling'    => $idlingCount,
                'parked'    => $parkedCount,
                // Deprecated alias for 'parked', kept so a cached frontend
                // build served mid-deploy does not read a missing key.
                'off'       => $parkedCount,
                'no_signal' => $noSignalCount,
            ],
            'today' => [
                'trips'         => $todayTrips,
                'distance_km'   => round($todayDistance / 1000, 2),
            ],
            'alerts' => [
                'open' => $openAlerts,
            ],
            'last_updated' => now(),
        ]);
    }

    /**
     * Speed + ignition -> live movement state. Safee reports ignition as one of
     * "Moving" | "IgnitionOn" | "IgnitionOff" | "Towing"; the engine is running
     * for the first two only.
     *
     * Mirrors movementStateOf() in the frontend's src/lib/api.ts. Staleness is
     * handled by the caller, so "no_signal" is not returned here.
     *
     * @return 'moving'|'towing'|'idle'|'parked'
     */
    private static function movementState(float $speed, ?string $ignitionStatus): string
    {
        $inMotion = $speed > 0;

        return match ($ignitionStatus) {
            'Towing'      => 'towing',
            'Moving'      => 'moving',
            'IgnitionOn'  => $inMotion ? 'moving' : 'idle',
            'IgnitionOff' => $inMotion ? 'towing' : 'parked',
            // Unknown or missing ignition reading - speed is all we have.
            default       => $inMotion ? 'moving' : 'parked',
        };
    }
}
