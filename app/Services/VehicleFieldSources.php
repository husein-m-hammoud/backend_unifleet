<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The vehicle fields whose value can come either from the provider API or from
 * UNIFLEET, and the rules for each. One place, read by the poller (what to
 * write), the edit endpoint (what may be edited) and the settings screen.
 *
 * source = api      → poller writes the API value; editing is refused
 * source = unifleet → edited in UNIFLEET; poller never overwrites it
 */
class VehicleFieldSources
{
    public const API      = 'api';
    public const UNIFLEET = 'unifleet';

    /** Status values that mean "not working" — alerts are skipped for these. */
    public const OUT_OF_SERVICE = ['breakdown', 'maintenance'];

    /** field => definition. `values` = allowed values (null = free text). */
    public const FIELDS = [
        'plate_no' => [
            'label'  => 'Plate number',
            'values' => null,
            'max'    => 50,
        ],
        'door_number' => [
            'label'  => 'Door number',
            'values' => null,
            'max'    => 50,
        ],
        'ownership' => [
            'label'  => 'Ownership',
            'values' => ['owned', 'rental'],
            'max'    => null,
        ],
        'operational_status' => [
            'label'  => 'Status',
            'values' => ['working', 'breakdown', 'maintenance'],
            'max'    => null,
        ],
    ];

    /**
     * @param array<string, array{source: string, api_key: ?string}>|null $config
     *        injected in tests; otherwise read from vehicle_field_sources
     */
    public function __construct(private ?array $config = null)
    {
    }

    /** @return array<string, array{source: string, api_key: ?string}> */
    public function config(): array
    {
        if ($this->config !== null) {
            return $this->config;
        }

        $rows = DB::table('vehicle_field_sources')->get()->keyBy('field');
        $out  = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $row = $rows->get($field);
            $out[$field] = [
                'source'  => $row->source ?? ($field === 'plate_no' ? self::API : self::UNIFLEET),
                'api_key' => $row->api_key ?? ($field === 'plate_no' ? 'plateNo' : null),
            ];
        }

        return $this->config = $out;
    }

    public function isFromApi(string $field): bool
    {
        return ($this->config()[$field]['source'] ?? self::UNIFLEET) === self::API;
    }

    /**
     * Attributes the poller should write for one vehicle/list-info row, plus the
     * raw `api_values` snapshot. A field is written only when its source is API
     * AND the configured key is present with a usable value — an API that
     * doesn't send the key never blanks our data.
     *
     * $isNew: a brand-new vehicle always takes the API plate (we have none yet).
     *
     * @return array{attributes: array<string, mixed>, api_values: array<string, mixed>}
     */
    public function fromApiRow(array $row, bool $isNew): array
    {
        $attributes = [];
        $apiValues  = [];

        foreach ($this->config() as $field => $cfg) {
            $key = $cfg['api_key'];
            if (! $key) {
                continue;
            }
            $raw = data_get($row, $key);
            if ($raw === null || $raw === '') {
                continue;
            }
            $apiValues[$field] = is_scalar($raw) ? (string) $raw : json_encode($raw);

            $value = $this->normalize($field, $raw);
            if ($value === null) {
                continue; // e.g. an ownership string we can't map
            }
            if ($cfg['source'] === self::API || ($isNew && $field === 'plate_no')) {
                $attributes[$field] = $value;
            }
        }

        return ['attributes' => $attributes, 'api_values' => $apiValues];
    }

    /** Map an API / user value onto the field's stored form, or null if unusable. */
    public function normalize(string $field, mixed $raw): ?string
    {
        if (! is_scalar($raw)) {
            return null;
        }
        $v = trim((string) $raw);
        if ($v === '') {
            return null;
        }

        return match ($field) {
            'ownership' => match (true) {
                (bool) preg_match('/^(own|owned|company|unimac)$/i', $v)      => 'owned',
                (bool) preg_match('/^(rent|rental|rented|hire|hired)$/i', $v) => 'rental',
                default                                                        => null,
            },
            'operational_status' => match (true) {
                (bool) preg_match('/^(working|active|ok|running|in service)$/i', $v)  => 'working',
                (bool) preg_match('/^(breakdown|break down|b\/?d|broken)$/i', $v)      => 'breakdown',
                (bool) preg_match('/^(maintenance|maint|service|repair|workshop)$/i', $v) => 'maintenance',
                default                                                                => null,
            },
            default => mb_substr($v, 0, self::FIELDS[$field]['max'] ?? 255),
        };
    }
}
