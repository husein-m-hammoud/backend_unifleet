<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\Vehicle;
use App\Models\Zone;
use App\Models\ZoneTrip;
use App\Services\ZoneLocator;
use App\Services\ZoneTripTracker;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Planned zone-to-zone trips (Unimac IT, meeting 2026-12-21).
 *
 * - Everything is scoped through `vehicleQuery()`: a user only sees and
 *   dispatches vehicles they can see.
 * - Reads: page grant `trips` (route middleware). Writes: canEditVehicles()
 *   (managers, or a scoped user granted vehicle editing). Support reads only.
 * - Create is refused unless the vehicle's latest fix is inside the From zone
 *   and is not older than the No-signal threshold. Both zones need a map
 *   boundary, otherwise neither the start rule nor arrival can be checked.
 */
class ZoneTripController extends Controller
{
    /** GET /api/zone-trips?status=&vehicle_id=&from=&to= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status'     => ['nullable', 'in:in_progress,arrived,cancelled'],
            'vehicle_id' => ['nullable', 'integer'],
            'from'       => ['nullable', 'date'],
            'to'         => ['nullable', 'date'],
        ]);

        $visible = $request->user()->vehicleQuery()->select('vehicles.id');

        $trips = ZoneTrip::with(['vehicle:id,plate_no,type,provider', 'fromZone:id,name', 'toZone:id,name', 'creator:id,name', 'canceller:id,name'])
            ->whereIn('vehicle_id', $visible)
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['vehicle_id'] ?? null, fn ($q, $v) => $q->where('vehicle_id', $v))
            ->when($data['from'] ?? null, fn ($q, $f) => $q->where('started_at', '>=', Carbon::parse($f)))
            ->when($data['to'] ?? null, fn ($q, $t) => $q->where('started_at', '<=', Carbon::parse($t)))
            // Open trips first, then newest.
            ->orderByRaw("CASE WHEN status = 'in_progress' THEN 0 ELSE 1 END")
            ->orderByDesc('started_at')
            ->limit(300)
            ->get()
            ->map(fn (ZoneTrip $t) => $this->format($t));

        return response()->json($trips);
    }

    /**
     * GET /api/zone-trips/where/{vehicleId} — where the vehicle is now, for the
     * create form: its latest fix, whether that fix is fresh, the zones it is
     * inside, and any open trip that would block a new one.
     */
    public function where(Request $request, int $vehicleId): JsonResponse
    {
        $vehicle = $this->accessibleVehicle($request, $vehicleId);

        return response()->json($this->locate($vehicle, new ZoneLocator()));
    }

    /** POST /api/zone-trips — {vehicle_id, from_zone_id, to_zone_id, notes?} */
    public function store(Request $request): JsonResponse
    {
        $this->ensureCanWrite($request);

        $data = $request->validate([
            'vehicle_id'   => ['required', 'integer'],
            'from_zone_id' => ['required', 'integer', 'exists:zones,id'],
            'to_zone_id'   => ['required', 'integer', 'exists:zones,id', 'different:from_zone_id'],
            'notes'        => ['nullable', 'string', 'max:2000'],
        ], [
            'to_zone_id.different' => 'The destination must be a different zone.',
        ]);

        $vehicle = $this->accessibleVehicle($request, (int) $data['vehicle_id']);
        $from    = Zone::findOrFail($data['from_zone_id']);
        $to      = Zone::findOrFail($data['to_zone_id']);
        $locator = new ZoneLocator();

        foreach (['from_zone_id' => $from, 'to_zone_id' => $to] as $field => $zone) {
            if (! $locator->hasBoundary($zone->id)) {
                throw ValidationException::withMessages([
                    $field => "Zone “{$zone->name}” has no map boundary, so the trip can't be checked.",
                ]);
            }
        }

        $where = $this->locate($vehicle, $locator);

        if ($where['open_trip']) {
            throw ValidationException::withMessages([
                'vehicle_id' => "{$vehicle->plate_no} already has a trip in progress ({$where['open_trip']['from']} → {$where['open_trip']['to']}). Finish or cancel it first.",
            ]);
        }
        if (! $where['position']) {
            throw ValidationException::withMessages([
                'vehicle_id' => "{$vehicle->plate_no} has no GPS position, so we can't confirm it is in {$from->name}.",
            ]);
        }
        if (! $where['position']['fresh']) {
            throw ValidationException::withMessages([
                'vehicle_id' => "{$vehicle->plate_no}'s last position is too old (No signal), so we can't confirm it is in {$from->name}.",
            ]);
        }
        if (! in_array($from->id, array_column($where['zones'], 'id'), true)) {
            $now = $where['zones'] ? 'It is in: ' . implode(', ', array_column($where['zones'], 'name')) . '.' : 'It is not inside any zone.';
            throw ValidationException::withMessages([
                'from_zone_id' => "{$vehicle->plate_no} is not in {$from->name} right now. {$now}",
            ]);
        }

        $trip = DB::transaction(function () use ($vehicle, $data, $where, $request) {
            // Re-check under a lock so two clicks can't open two trips.
            $locked = ZoneTrip::open()->where('vehicle_id', $vehicle->id)->lockForUpdate()->exists();
            if ($locked) {
                throw ValidationException::withMessages(['vehicle_id' => 'This vehicle already has a trip in progress.']);
            }

            return ZoneTrip::create([
                'vehicle_id'   => $vehicle->id,
                'from_zone_id' => $data['from_zone_id'],
                'to_zone_id'   => $data['to_zone_id'],
                'status'       => ZoneTrip::IN_PROGRESS,
                'notes'        => $data['notes'] ?? null,
                'start_lat'    => $where['position']['lat'],
                'start_lon'    => $where['position']['lon'],
                'started_at'   => now(),
                'created_by'   => $request->user()->id,
            ]);
        });

        return response()->json($this->format($trip->load(['vehicle', 'fromZone', 'toZone', 'creator'])), 201);
    }

    /** POST /api/zone-trips/{id}/cancel */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->ensureCanWrite($request);
        $trip = $this->accessibleTrip($request, $id);

        if ($trip->status !== ZoneTrip::IN_PROGRESS) {
            throw ValidationException::withMessages(['trip' => 'Only a trip in progress can be cancelled.']);
        }

        $trip->update([
            'status'       => ZoneTrip::CANCELLED,
            'cancelled_at' => now(),
            'cancelled_by' => $request->user()->id,
        ]);
        // Freeze the figures at the cancel time.
        (new ZoneTripTracker())->refreshStats($trip);

        return response()->json($this->format($trip->load(['vehicle', 'fromZone', 'toZone', 'creator', 'canceller'])));
    }

    /**
     * GET /api/zone-trips/{id}/path — the GPS trace for the trip window
     * (created → arrived / cancelled / now) plus both zones' polygons, for the
     * detail map.
     */
    public function path(Request $request, int $id): JsonResponse
    {
        $trip  = $this->accessibleTrip($request, $id);
        $until = $trip->arrived_at ?? $trip->cancelled_at;

        $points = DB::table('vehicle_positions')
            ->where('vehicle_id', $trip->vehicle_id)
            ->where('lat', '!=', 0)
            ->where('time', '>', $trip->started_at)
            ->when($until, fn ($q) => $q->where('time', '<=', $until))
            ->orderBy('time')
            ->limit(5000)
            ->get(['time', 'lat', 'lon', 'speed'])
            ->map(fn ($p) => [
                'time'  => Carbon::parse($p->time)->utc()->toIso8601String(),
                'lat'   => (float) $p->lat,
                'lon'   => (float) $p->lon,
                'speed' => (float) $p->speed,
            ]);

        $polygons = fn (int $zoneId) => \App\Models\Geofence::active()->where('zone_id', $zoneId)->get(['points_json'])
            ->map(fn ($g) => collect(is_array($g->points_json) ? $g->points_json : json_decode((string) $g->points_json, true))
                ->map(fn ($pt) => ['lat' => (float) $pt['lat'], 'lon' => (float) $pt['lon']])->values())
            ->values();

        return response()->json([
            'points' => $points,
            'from_zone_polygons' => $polygons($trip->from_zone_id),
            'to_zone_polygons'   => $polygons($trip->to_zone_id),
        ]);
    }

    /**
     * POST /api/zone-trips/refresh — run the tracker now for the caller's open
     * trips, so the page doesn't have to wait for the next poll.
     */
    public function refresh(Request $request): JsonResponse
    {
        $ids = ZoneTrip::open()
            ->whereIn('vehicle_id', $request->user()->vehicleQuery()->select('vehicles.id'))
            ->pluck('vehicle_id')
            ->all();

        return response()->json((new ZoneTripTracker())->track($ids));
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * @return array{position: ?array{lat: float, lon: float, time: string, fresh: bool}, zones: array<int, array{id: int, name: string}>, open_trip: ?array}
     */
    private function locate(Vehicle $vehicle, ZoneLocator $locator): array
    {
        $fix = DB::table('vehicle_positions')
            ->where('vehicle_id', $vehicle->id)
            ->where('lat', '!=', 0)
            ->orderByDesc('time')
            ->first(['time', 'lat', 'lon']);

        $position = null;
        $zones    = [];

        if ($fix) {
            $lat  = (float) $fix->lat;
            $lon  = (float) $fix->lon;
            $time = Carbon::parse($fix->time)->utc();
            // Same rule as the "No signal" status: older than the threshold =
            // we don't know where the vehicle is now.
            $thresholdMin = max(5, (int) round(((float) Setting::get('no_signal_threshold_hours', 24)) * 60));

            $position = [
                'lat'   => $lat,
                'lon'   => $lon,
                'time'  => $time->toIso8601String(),
                'fresh' => $time->gte(now()->subMinutes($thresholdMin)),
            ];
            $ids   = $locator->zoneIdsAt($lat, $lon);
            $zones = Zone::whereIn('id', $ids ?: [0])->orderBy('name')->get(['id', 'name'])
                ->map(fn (Zone $z) => ['id' => $z->id, 'name' => $z->name])->all();
        }

        $open = ZoneTrip::open()->with(['fromZone:id,name', 'toZone:id,name'])->where('vehicle_id', $vehicle->id)->first();

        return [
            'position'  => $position,
            'zones'     => $zones,
            'open_trip' => $open ? ['id' => $open->id, 'from' => $open->fromZone?->name, 'to' => $open->toZone?->name] : null,
        ];
    }

    private function format(ZoneTrip $t): array
    {
        $end = $t->arrived_at ?? $t->cancelled_at;

        return [
            'id'          => $t->id,
            'status'      => $t->status,
            'vehicle'     => $t->vehicle ? [
                'id'       => $t->vehicle->id,
                'plate_no' => $t->vehicle->plate_no,
                'type'     => $t->vehicle->type,
                'provider' => $t->vehicle->provider,
            ] : null,
            'from_zone'   => $t->fromZone ? ['id' => $t->fromZone->id, 'name' => $t->fromZone->name] : null,
            'to_zone'     => $t->toZone ? ['id' => $t->toZone->id, 'name' => $t->toZone->name] : null,
            'notes'       => $t->notes,
            'started_at'  => $t->started_at?->toIso8601String(),
            'departed_at' => $t->departed_at?->toIso8601String(),
            'arrived_at'  => $t->arrived_at?->toIso8601String(),
            'cancelled_at' => $t->cancelled_at?->toIso8601String(),
            // Created → arrived. For an open trip the UI counts up from started_at.
            'duration_minutes' => $t->arrived_at ? (int) round($t->started_at->diffInMinutes($t->arrived_at)) : null,
            // Left zone A → arrived in zone B: the actual driving leg.
            'travel_minutes'   => ($t->arrived_at && $t->departed_at) ? (int) round($t->departed_at->diffInMinutes($t->arrived_at)) : null,
            'start'       => $t->start_lat !== null ? ['lat' => (float) $t->start_lat, 'lon' => (float) $t->start_lon] : null,
            // Latest fix inside the window: the B end of the route while open.
            'last'        => $t->last_lat !== null ? ['lat' => (float) $t->last_lat, 'lon' => (float) $t->last_lon] : null,
            // Same figures as a provider trip (metres, km/h, seconds).
            'distance'     => (float) $t->distance,
            'avg_speed'    => (float) $t->avg_speed,
            'max_speed'    => (float) $t->max_speed,
            'driving_time' => (int) $t->driving_time,
            'idle_time'    => (int) $t->idle_time,
            'fix_count'    => (int) $t->fix_count,
            'stats_at'     => $t->stats_at?->toIso8601String(),
            'arrival'     => $t->arrival_lat !== null ? ['lat' => (float) $t->arrival_lat, 'lon' => (float) $t->arrival_lon] : null,
            'created_by'  => $t->creator?->name,
            'cancelled_by' => $t->relationLoaded('canceller') ? $t->canceller?->name : null,
            'ended_at'    => $end?->toIso8601String(),
        ];
    }

    private function ensureCanWrite(Request $request): void
    {
        if (! $request->user()?->canEditVehicles()) {
            throw new AccessDeniedHttpException('You do not have permission to manage trips.');
        }
    }

    private function accessibleVehicle(Request $request, int $id): Vehicle
    {
        $vehicle = $request->user()->vehicleQuery()->whereKey($id)->first();
        if (! $vehicle) {
            throw ValidationException::withMessages(['vehicle_id' => 'Vehicle not found or not accessible.']);
        }

        return $vehicle;
    }

    private function accessibleTrip(Request $request, int $id): ZoneTrip
    {
        $trip = ZoneTrip::whereKey($id)
            ->whereIn('vehicle_id', $request->user()->vehicleQuery()->select('vehicles.id'))
            ->first();
        if (! $trip) {
            throw new NotFoundHttpException('Trip not found.');
        }

        return $trip;
    }
}
