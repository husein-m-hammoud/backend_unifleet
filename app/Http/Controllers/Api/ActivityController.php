<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Vehicle;
use App\Models\VehicleZoneChangelog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Activities: a named job in one zone with a set of vehicles (Unimac IT,
 * meeting 2026-12-21).
 *
 * Rules:
 *  - Adding a vehicle REPLACES its zone assignment (`vehicle_zone`) with the
 *    activity's zone, so the Zones page, the map's zone filter and the
 *    unauthorized-zone alert all follow the activity with no extra wiring.
 *  - A vehicle is on at most one activity. Adding it to a new one moves it
 *    (it leaves the old one) and the response lists those moves.
 *  - Removing a vehicle, or deleting the activity, takes the activity's zone
 *    off the vehicle. A vehicle left with no zones is unrestricted again.
 *  - Every zone change is written to `vehicle_zone_changelogs` with
 *    source = 'activity', so the Vehicle Access history shows why it changed.
 *
 * Reads: managers + support (canViewAdmin). Writes: managers only.
 */
class ActivityController extends Controller
{
    /** GET /api/activities */
    public function index(Request $request): JsonResponse
    {
        $this->ensureCanView($request);

        $activities = Activity::with(['zone.site', 'vehicles:id,plate_no,type,provider', 'creator:id,name'])
            ->orderBy('name')
            ->get()
            ->map(fn (Activity $a) => $this->format($a));

        return response()->json($activities);
    }

    /** POST /api/activities — {name, zone_id, notes?, vehicle_ids[]} */
    public function store(Request $request): JsonResponse
    {
        $this->ensureManager($request);
        $data = $this->validated($request, creating: true);

        $moved = [];
        $activity = DB::transaction(function () use ($data, $request, &$moved) {
            $activity = Activity::create([
                'name'       => trim($data['name']),
                'zone_id'    => $data['zone_id'],
                'notes'      => $data['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);
            $moved = $this->syncVehicles($activity, $data['vehicle_ids'] ?? [], $request, zoneChanged: true);

            return $activity;
        });

        return response()->json($this->formatWithMoves($activity, $moved), 201);
    }

    /** PUT /api/activities/{id} — any of {name, zone_id, notes, vehicle_ids[]} */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->ensureManager($request);
        $activity = Activity::findOrFail($id);
        $data = $this->validated($request, creating: false);

        $moved = [];
        DB::transaction(function () use ($activity, $data, $request, &$moved) {
            $oldZoneId = $activity->zone_id;
            $activity->fill(array_filter([
                'name'    => isset($data['name']) ? trim($data['name']) : null,
                'zone_id' => $data['zone_id'] ?? null,
            ], fn ($v) => $v !== null));
            if (array_key_exists('notes', $data)) {
                $activity->notes = $data['notes'];
            }
            $activity->save();

            $zoneChanged = $activity->zone_id !== $oldZoneId;
            $vehicleIds  = $data['vehicle_ids'] ?? $activity->vehicles()->pluck('vehicles.id')->all();

            $moved = $this->syncVehicles($activity, $vehicleIds, $request, $zoneChanged, $oldZoneId);
        });

        return response()->json($this->formatWithMoves($activity, $moved));
    }

    /** DELETE /api/activities/{id} — releases its vehicles from the activity's zone. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->ensureManager($request);
        $activity = Activity::findOrFail($id);

        DB::transaction(function () use ($activity, $request) {
            foreach ($activity->vehicles as $vehicle) {
                $this->releaseZone($vehicle, $activity->zone_id, $request, $activity->name);
            }
            $activity->delete(); // cascades activity_vehicle
        });

        return response()->json(['message' => 'Activity deleted.']);
    }

    // ── Core ──────────────────────────────────────────────────────────────────

    /**
     * Make the activity's vehicle set equal to $vehicleIds and apply the zone
     * rules. Returns [{plate_no, from}] for vehicles taken off another activity.
     */
    private function syncVehicles(Activity $activity, array $vehicleIds, Request $request, bool $zoneChanged, ?int $oldZoneId = null): array
    {
        $vehicleIds = array_values(array_unique(array_map('intval', $vehicleIds)));
        $current    = $activity->vehicles()->pluck('vehicles.id')->all();

        // Removed: take the activity's zone (the old one, if it just changed) off.
        $removed = array_diff($current, $vehicleIds);
        foreach (Vehicle::whereIn('id', $removed)->get() as $vehicle) {
            $this->releaseZone($vehicle, $oldZoneId ?? $activity->zone_id, $request, $activity->name);
        }

        // Moved from another activity: record it, the pivot row is re-pointed below.
        $moved = DB::table('activity_vehicle')
            ->join('activities', 'activities.id', '=', 'activity_vehicle.activity_id')
            ->join('vehicles', 'vehicles.id', '=', 'activity_vehicle.vehicle_id')
            ->whereIn('activity_vehicle.vehicle_id', $vehicleIds)
            ->where('activity_vehicle.activity_id', '!=', $activity->id)
            ->get(['vehicles.plate_no', 'activities.name as from'])
            ->map(fn ($r) => ['plate_no' => $r->plate_no, 'from' => $r->from])
            ->all();
        DB::table('activity_vehicle')
            ->whereIn('vehicle_id', $vehicleIds)
            ->where('activity_id', '!=', $activity->id)
            ->delete();

        $activity->vehicles()->sync($vehicleIds);

        // Added (or all, when the zone changed): zone set = [activity zone].
        $toAssign = $zoneChanged ? $vehicleIds : array_diff($vehicleIds, $current);
        foreach (Vehicle::whereIn('id', $toAssign)->get() as $vehicle) {
            $old = $vehicle->zones()->pluck('zones.name')->all();
            $vehicle->zones()->sync([$activity->zone_id]);
            $new = $vehicle->zones()->pluck('zones.name')->all();
            VehicleZoneChangelog::record($vehicle, $old, $new, 'activity', $request->user()?->id, $request->ip(), $activity->name);
        }

        return $moved;
    }

    /** Remove one zone from a vehicle's assignment and log it. */
    private function releaseZone(Vehicle $vehicle, int $zoneId, Request $request, string $activityName): void
    {
        $old = $vehicle->zones()->pluck('zones.name')->all();
        $vehicle->zones()->detach($zoneId);
        $new = $vehicle->zones()->pluck('zones.name')->all();
        VehicleZoneChangelog::record($vehicle, $old, $new, 'activity', $request->user()?->id, $request->ip(), $activityName);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'name'          => [$req, 'string', 'max:255'],
            'zone_id'       => [$req, 'integer', 'exists:zones,id'],
            'notes'         => ['sometimes', 'nullable', 'string', 'max:2000'],
            'vehicle_ids'   => [$creating ? 'present' : 'sometimes', 'array'],
            'vehicle_ids.*' => ['integer', 'exists:vehicles,id'],
        ]);
    }

    private function formatWithMoves(Activity $activity, array $moved): array
    {
        $activity->load(['zone.site', 'vehicles:id,plate_no,type,provider', 'creator:id,name']);

        return $this->format($activity) + ['moved' => $moved];
    }

    private function format(Activity $a): array
    {
        return [
            'id'         => $a->id,
            'name'       => $a->name,
            'notes'      => $a->notes,
            'zone'       => $a->zone ? [
                'id'             => $a->zone->id,
                'name'           => $a->zone->name,
                'site'           => $a->zone->site ? ['id' => $a->zone->site->id, 'name' => $a->zone->site->name] : null,
                'has_boundary'   => $a->zone->geofences()->exists(),
            ] : null,
            'vehicles'   => $a->vehicles->map(fn (Vehicle $v) => [
                'id'       => $v->id,
                'plate_no' => $v->plate_no,
                'type'     => $v->type,
                'provider' => $v->provider,
            ])->values(),
            'created_by' => $a->creator?->name,
            'created_at' => $a->created_at,
            'updated_at' => $a->updated_at,
        ];
    }

    private function ensureManager(Request $request): void
    {
        if (! $request->user()?->isManager()) {
            throw new AccessDeniedHttpException('Admin access required.');
        }
    }

    private function ensureCanView(Request $request): void
    {
        if (! $request->user()?->canViewAdmin()) {
            throw new AccessDeniedHttpException('Admin access required.');
        }
    }
}
