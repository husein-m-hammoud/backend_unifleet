<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use App\Models\VehicleDetailChangelog;
use App\Services\VehicleFieldSources;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Vehicle details the provider API doesn't give us — plate (overridable), door
 * number, ownership, operational status — and the per-field source setting.
 * Requested by Unimac IT, meeting 2026-12-21. Rules in {@see VehicleFieldSources}.
 */
class VehicleDetailsController extends Controller
{
    /**
     * PUT /api/vehicles/{id}/details — any of {plate_no, door_number, ownership,
     * operational_status, status_note}. canEditVehicles(). A field whose source
     * is "API" is refused: the next sync would overwrite it anyway.
     */
    public function update(Request $request, int $id, VehicleFieldSources $sources): JsonResponse
    {
        if (! $request->user()?->canEditVehicles()) {
            throw new AccessDeniedHttpException('You do not have permission to edit vehicles.');
        }

        $vehicle = $request->user()->vehicleQuery()->whereKey($id)->first();
        if (! $vehicle) {
            throw ValidationException::withMessages(['vehicle' => 'Vehicle not found or not accessible.']);
        }

        $data = $request->validate([
            'plate_no'           => ['sometimes', 'required', 'string', 'max:50'],
            'door_number'        => ['sometimes', 'nullable', 'string', 'max:50'],
            'ownership'          => ['sometimes', 'nullable', Rule::in(VehicleFieldSources::FIELDS['ownership']['values'])],
            'operational_status' => ['sometimes', 'required', Rule::in(VehicleFieldSources::FIELDS['operational_status']['values'])],
            'status_note'        => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        foreach (array_keys(VehicleFieldSources::FIELDS) as $field) {
            if (array_key_exists($field, $data) && $sources->isFromApi($field)) {
                $label = VehicleFieldSources::FIELDS[$field]['label'];
                throw ValidationException::withMessages([
                    $field => "{$label} comes from the API. Change its source to UNIFLEET in Settings → Vehicle fields to edit it here.",
                ]);
            }
        }

        // Empty strings → null, trimmed.
        foreach (['plate_no', 'door_number', 'status_note'] as $f) {
            if (array_key_exists($f, $data) && is_string($data[$f])) {
                $data[$f] = trim($data[$f]) === '' ? null : trim($data[$f]);
            }
        }

        DB::transaction(function () use ($vehicle, $data, $request) {
            $note = $data['status_note'] ?? null;

            foreach (array_keys(VehicleFieldSources::FIELDS) as $field) {
                if (! array_key_exists($field, $data) || (string) $vehicle->{$field} === (string) $data[$field]) {
                    continue;
                }
                VehicleDetailChangelog::create([
                    'vehicle_id' => $vehicle->id,
                    'field'      => $field,
                    'old_value'  => $vehicle->{$field},
                    'new_value'  => $data[$field],
                    'source'     => 'manual',
                    'note'       => $field === 'operational_status' ? $note : null,
                    'user_id'    => $request->user()->id,
                    'changed_at' => now(),
                ]);
                if ($field === 'operational_status') {
                    $vehicle->operational_status_changed_at = now();
                }
                $vehicle->{$field} = $data[$field];
            }

            if (array_key_exists('status_note', $data)) {
                $vehicle->status_note = $data['status_note'];
            }
            // Back to working clears the breakdown note.
            if (($data['operational_status'] ?? null) === 'working' && ! array_key_exists('status_note', $data)) {
                $vehicle->status_note = null;
            }

            $vehicle->save();
        });

        return response()->json(self::details($vehicle->fresh(), $sources));
    }

    /** GET /api/vehicles/{id}/detail-log — last 50 detail changes. */
    public function log(Request $request, int $id): JsonResponse
    {
        $vehicle = $request->user()->vehicleQuery()->whereKey($id)->firstOrFail();

        $rows = VehicleDetailChangelog::with('user:id,name')
            ->where('vehicle_id', $vehicle->id)
            ->orderByDesc('changed_at')
            ->limit(50)
            ->get()
            ->map(fn (VehicleDetailChangelog $l) => [
                'id'         => $l->id,
                'field'      => $l->field,
                'label'      => VehicleFieldSources::FIELDS[$l->field]['label'] ?? $l->field,
                'old_value'  => $l->old_value,
                'new_value'  => $l->new_value,
                'source'     => $l->source,
                'note'       => $l->note,
                'changed_by' => match ($l->source) {
                    'api'    => 'API sync',
                    'import' => 'Asset list import',
                    default  => $l->user?->name ?? 'System',
                },
                'changed_at' => $l->changed_at,
            ]);

        return response()->json($rows);
    }

    /** GET /api/settings/vehicle-fields */
    public function sources(VehicleFieldSources $sources): JsonResponse
    {
        return response()->json($this->sourcesPayload($sources));
    }

    /**
     * PUT /api/settings/vehicle-fields — {fields: {plate_no: {source, api_key}, …}}.
     * Manager-only (route middleware). Logged to setting_changelogs.
     */
    public function updateSources(Request $request): JsonResponse
    {
        $fields = array_keys(VehicleFieldSources::FIELDS);
        $data = $request->validate([
            'fields'           => ['required', 'array'],
            'fields.*.source'  => ['required', Rule::in([VehicleFieldSources::API, VehicleFieldSources::UNIFLEET])],
            'fields.*.api_key' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.]+$/'],
        ], [
            'fields.*.api_key.regex' => 'The API field name may only contain letters, digits, "_" and "." (for nested keys).',
        ]);

        foreach ($data['fields'] as $field => $cfg) {
            if (! in_array($field, $fields, true)) {
                throw ValidationException::withMessages(['fields' => "Unknown field “{$field}”."]);
            }
            if ($cfg['source'] === VehicleFieldSources::API && empty($cfg['api_key'])) {
                $label = VehicleFieldSources::FIELDS[$field]['label'];
                throw ValidationException::withMessages([
                    "fields.{$field}.api_key" => "{$label}: enter the API field name to read it from the API.",
                ]);
            }
        }

        DB::transaction(function () use ($data, $request) {
            foreach ($data['fields'] as $field => $cfg) {
                $old = DB::table('vehicle_field_sources')->where('field', $field)->first();
                $new = ['source' => $cfg['source'], 'api_key' => $cfg['api_key'] ?: null];
                if ($old && $old->source === $new['source'] && $old->api_key === $new['api_key']) {
                    continue;
                }
                DB::table('vehicle_field_sources')->updateOrInsert(
                    ['field' => $field],
                    $new + ['updated_by' => $request->user()->id, 'updated_at' => now(), 'created_at' => $old->created_at ?? now()],
                );
                \App\Models\SettingChangelog::create([
                    'setting_key'   => "vehicle_field_source.{$field}",
                    'setting_label' => 'Vehicle field source: ' . VehicleFieldSources::FIELDS[$field]['label'],
                    'old_value'     => $old ? $old->source . ($old->api_key ? " ({$old->api_key})" : '') : null,
                    'new_value'     => $new['source'] . ($new['api_key'] ? " ({$new['api_key']})" : ''),
                    'user_id'       => $request->user()->id,
                    'ip_address'    => $request->ip(),
                    'changed_at'    => now(),
                ]);
            }
        });

        return response()->json($this->sourcesPayload(new VehicleFieldSources()));
    }

    // ── Shared ────────────────────────────────────────────────────────────────

    /** The details block added to every vehicle payload. */
    public static function details(Vehicle $v, ?VehicleFieldSources $sources = null): array
    {
        return [
            'door_number'        => $v->door_number,
            'ownership'          => $v->ownership,
            'operational_status' => $v->operational_status ?? 'working',
            'status_note'        => $v->status_note,
            'status_changed_at'  => $v->operational_status_changed_at,
            'api_values'         => $v->api_values ?? (object) [],
        ];
    }

    private function sourcesPayload(VehicleFieldSources $sources): array
    {
        $cfg = $sources->config();

        return collect(VehicleFieldSources::FIELDS)->map(fn ($def, $field) => [
            'field'   => $field,
            'label'   => $def['label'],
            'values'  => $def['values'],
            'source'  => $cfg[$field]['source'],
            'api_key' => $cfg[$field]['api_key'],
        ])->values()->all();
    }
}
