<?php

namespace Database\Seeders;

use App\Models\VehicleDetailChangelog;
use App\Services\VehicleFieldSources;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Fills vehicles.ownership (owned | rental) from Unimac IT's own asset list —
 * the "Asset Data" sheet of the workbook Kamel sent on 2026-12-19 (401 units:
 * 273 owned, 128 rental). Extracted once to data/unimac_asset_ownership.json.
 *
 * Matching: normalised plate (letters + digits, upper case) of our vehicle
 * against the sheet's Plate No OR its Door Number — the provider sometimes puts
 * the fleet number in the plate field (e.g. "ASR-1484"). Notes the provider
 * appends after the plate are ignored: "TL-1039 (not fo )" → "TL-1039".
 *
 * Safe to re-run:
 *  - only fills vehicles whose ownership is still EMPTY, never overwrites a
 *    value someone set by hand;
 *  - does nothing when Ownership's source is set to "API" in Settings;
 *  - each change is logged in the vehicle's detail history.
 *
 * Runs automatically once on deploy via migration
 * 2026_12_27_000006_seed_vehicle_ownership_from_asset_list. Re-run by hand:
 *   php artisan db:seed --class=VehicleOwnershipSeeder
 */
class VehicleOwnershipSeeder extends Seeder
{
    public const NOTE = 'From Unimac asset list (Dec 2026)';

    /** @return array{matched: int, filled: int, already_set: int, unmatched_vehicles: int} */
    public function run(): array
    {
        $stats = ['matched' => 0, 'filled' => 0, 'already_set' => 0, 'unmatched_vehicles' => 0];

        if ((new VehicleFieldSources())->isFromApi('ownership')) {
            $this->say('Ownership comes from the API (Settings) — nothing seeded.');

            return $stats;
        }

        $data = json_decode(file_get_contents(__DIR__ . '/data/unimac_asset_ownership.json'), true);
        $byKey = [];
        foreach ($data['rows'] as $row) {
            foreach ([$row['plate'] ?? null, $row['door_number'] ?? null] as $key) {
                $k = self::norm($key);
                if ($k !== '' && ! isset($byKey[$k])) {
                    $byKey[$k] = $row['ownership'];
                }
            }
        }

        DB::transaction(function () use ($byKey, &$stats) {
            $vehicles = DB::table('vehicles')->get(['id', 'plate_no', 'door_number', 'ownership']);

            foreach ($vehicles as $v) {
                $ownership = $byKey[self::norm($v->plate_no)]
                    ?? $byKey[self::norm(self::stripNote($v->plate_no))]
                    ?? $byKey[self::norm($v->door_number)]
                    ?? null;
                if ($ownership === null) {
                    $stats['unmatched_vehicles']++;
                    continue;
                }
                $stats['matched']++;

                if ($v->ownership !== null) {
                    $stats['already_set']++;
                    continue;
                }

                DB::table('vehicles')->where('id', $v->id)->update(['ownership' => $ownership]);
                VehicleDetailChangelog::create([
                    'vehicle_id' => $v->id,
                    'field'      => 'ownership',
                    'old_value'  => null,
                    'new_value'  => $ownership,
                    'source'     => 'import',
                    'note'       => self::NOTE,
                    'changed_at' => now(),
                ]);
                $stats['filled']++;
            }
        });

        $this->say(sprintf(
            'Ownership: %d vehicles matched the asset list, %d filled, %d already set (kept), %d not in the list.',
            $stats['matched'], $stats['filled'], $stats['already_set'], $stats['unmatched_vehicles'],
        ));

        return $stats;
    }

    public static function norm(?string $s): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $s));
    }

    /** "TL-1039 (not fo )" / "7373 TAA (OUT)XXX" → the part before the bracket. */
    public static function stripNote(?string $s): string
    {
        return trim((string) preg_replace('/\(.*$/', '', (string) $s));
    }

    private function say(string $msg): void
    {
        // $this->command is null when called from a migration.
        $this->command?->info($msg);
        if (! $this->command) {
            echo "  {$msg}\n";
        }
    }
}
