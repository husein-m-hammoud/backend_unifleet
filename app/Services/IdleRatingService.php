<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\VehicleTypeIdleBand;

/**
 * Labels a vehicle's idle share for a reporting period, using bands that
 * depend on what kind of machine it is.
 *
 * WHY PER TYPE: a single cut-off mislabels half the fleet. A tipper truck
 * idling 62% of its engine hours is burning money; an excavator idling 62% is
 * working, because digging happens standing still; a tower light idles ~100%
 * because it is a generator. The client's own manual report has used
 * per-equipment bands for months - this encodes that rather than inventing it.
 *
 * NOT the excessive-idling alert. That is minutes of continuous idling
 * (`idle_threshold` / VehicleTypeIdleThreshold) and fires in near-real time.
 * This is a share of engine-on time across a period, and only ever labels.
 */
class IdleRatingService
{
    public const NORMAL    = 'Normal';
    public const MEDIUM    = 'Medium Idle';
    public const HIGH      = 'High Idle';
    public const VERY_HIGH = 'Very High Idle';

    /** @var array<string, array{normal_max:int, medium_max:int, high_max:int}> */
    private array $byType;

    private array $fallback;

    /**
     * Both arguments exist so the rating rules can be exercised without a
     * database - the test connection is sqlite and this schema is
     * PostGIS-specific, so a test that had to read the table could not run at
     * all. Production always calls this with no arguments.
     *
     * @param  array<string, array{normal_max:float, medium_max:float, high_max:float}>|null  $byType
     * @param  array{normal_max:float, medium_max:float, high_max:float}|null  $fallback
     */
    public function __construct(?array $byType = null, ?array $fallback = null)
    {
        if ($byType !== null) {
            $this->byType  = $byType;
            $this->fallback = $fallback ?? ['normal_max' => 25.0, 'medium_max' => 50.0, 'high_max' => 75.0];

            return;
        }

        $this->byType = VehicleTypeIdleBand::all()
            ->keyBy(fn (VehicleTypeIdleBand $b) => strtoupper($b->type))
            ->map(fn (VehicleTypeIdleBand $b) => [
                'normal_max' => (float) $b->normal_max,
                'medium_max' => (float) $b->medium_max,
                'high_max'   => (float) $b->high_max,
            ])
            ->all();

        $this->fallback = [
            'normal_max' => (float) Setting::get('idle_band_normal_max', 25),
            'medium_max' => (float) Setting::get('idle_band_medium_max', 50),
            'high_max'   => (float) Setting::get('idle_band_high_max', 75),
        ];
    }

    /** The bands a type is rated against, falling back to the global settings. */
    public function bandsFor(?string $type): array
    {
        return $this->byType[strtoupper((string) $type)] ?? $this->fallback;
    }

    /**
     * @param  float|null  $idlePct  idle share of engine-on time, 0-100
     * @return string|null  null when there is no engine time to judge
     */
    public function rate(?string $type, ?float $idlePct): ?string
    {
        if ($idlePct === null) {
            return null;
        }

        $b = $this->bandsFor($type);

        return match (true) {
            $idlePct <= $b['normal_max'] => self::NORMAL,
            $idlePct <= $b['medium_max'] => self::MEDIUM,
            $idlePct <= $b['high_max']   => self::HIGH,
            default                      => self::VERY_HIGH,
        };
    }
}
