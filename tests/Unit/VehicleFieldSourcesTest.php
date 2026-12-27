<?php

namespace Tests\Unit;

use App\Services\VehicleFieldSources;
use PHPUnit\Framework\TestCase;

/**
 * The promise to the client: a field set to "UNIFLEET" is never overwritten by
 * the API sync, and a field set to "API" follows the API — but an API that
 * doesn't send the key never blanks our value.
 */
class VehicleFieldSourcesTest extends TestCase
{
    private function svc(array $overrides = []): VehicleFieldSources
    {
        return new VehicleFieldSources($overrides + [
            'plate_no'           => ['source' => 'api',      'api_key' => 'plateNo'],
            'door_number'        => ['source' => 'unifleet', 'api_key' => null],
            'ownership'          => ['source' => 'unifleet', 'api_key' => null],
            'operational_status' => ['source' => 'unifleet', 'api_key' => null],
        ]);
    }

    public function test_api_field_is_written_unifleet_field_is_not(): void
    {
        $r = $this->svc()->fromApiRow(['plateNo' => '1882 XXA', 'fleetNo' => 'TH-952'], isNew: false);

        $this->assertSame(['plate_no' => '1882 XXA'], $r['attributes']);
        $this->assertSame('1882 XXA', $r['api_values']['plate_no']);
    }

    public function test_plate_set_to_unifleet_is_kept_but_api_value_still_recorded(): void
    {
        $svc = $this->svc(['plate_no' => ['source' => 'unifleet', 'api_key' => 'plateNo']]);
        $r = $svc->fromApiRow(['plateNo' => 'WRONG 123'], isNew: false);

        $this->assertSame([], $r['attributes']);                 // our plate survives
        $this->assertSame('WRONG 123', $r['api_values']['plate_no']); // "API says …"
    }

    public function test_new_vehicle_always_takes_the_api_plate(): void
    {
        $svc = $this->svc(['plate_no' => ['source' => 'unifleet', 'api_key' => 'plateNo']]);

        $this->assertSame(['plate_no' => 'NEW 1'], $svc->fromApiRow(['plateNo' => 'NEW 1'], isNew: true)['attributes']);
    }

    public function test_when_provider_adds_a_field_it_is_a_settings_change(): void
    {
        $svc = $this->svc([
            'door_number'        => ['source' => 'api', 'api_key' => 'fleetNo'],
            'ownership'          => ['source' => 'api', 'api_key' => 'extra.ownership'],
            'operational_status' => ['source' => 'api', 'api_key' => 'state'],
        ]);
        $r = $svc->fromApiRow([
            'plateNo' => 'A 1', 'fleetNo' => 'TH-952', 'extra' => ['ownership' => 'Rented'], 'state' => 'B/D',
        ], isNew: false);

        $this->assertSame('TH-952', $r['attributes']['door_number']);
        $this->assertSame('rental', $r['attributes']['ownership']);           // nested key + mapped
        $this->assertSame('breakdown', $r['attributes']['operational_status']); // "B/D" → breakdown
    }

    public function test_missing_or_unmappable_api_value_never_blanks_ours(): void
    {
        $svc = $this->svc([
            'door_number' => ['source' => 'api', 'api_key' => 'fleetNo'],
            'ownership'   => ['source' => 'api', 'api_key' => 'ownership'],
        ]);
        $r = $svc->fromApiRow(['plateNo' => 'A 1', 'fleetNo' => '', 'ownership' => 'leased-ish'], isNew: false);

        $this->assertArrayNotHasKey('door_number', $r['attributes']);
        $this->assertArrayNotHasKey('ownership', $r['attributes']);
    }
}
