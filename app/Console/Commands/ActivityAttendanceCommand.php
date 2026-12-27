<?php

namespace App\Console\Commands;

use App\Services\ActivityAttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Runs the end-of-day "vehicle did not come to its activity" check.
 *
 * Scheduled every 5 minutes; it does the work only once per local day, at the
 * first run after `activity_day_end` + a short grace (so the last positions of
 * the day are stored). The day is then marked in `activity_attendance_checks`.
 *
 *   php artisan activities:check-attendance              # today, if the day has ended
 *   php artisan activities:check-attendance --date=2026-12-27 --force
 */
class ActivityAttendanceCommand extends Command
{
    protected $signature = 'activities:check-attendance
        {--date= : Local (Riyadh) date to check, YYYY-MM-DD. Default: today}
        {--force : Check even if the day is not over or was already checked}';

    protected $description = 'Alert for activity vehicles that did not enter their activity zone today';

    /** Minutes after day end before checking, so late fixes have arrived. */
    private const GRACE_MIN = 5;

    public function handle(ActivityAttendanceService $service): int
    {
        $tz    = ActivityAttendanceService::TZ;
        $now   = CarbonImmutable::now($tz);
        $day   = $this->option('date') ? CarbonImmutable::parse($this->option('date'), $tz)->startOfDay() : $now->startOfDay();
        $force = (bool) $this->option('force');

        [$h, $m] = ActivityAttendanceService::dayEnd();
        $dueAt = $day->setTime($h, $m)->addMinutes(self::GRACE_MIN);

        if (! $force && $now->lt($dueAt)) {
            return self::SUCCESS; // day not over yet — quiet, this runs every 5 min
        }
        if (! $force && DB::table('activity_attendance_checks')->where('day', $day->toDateString())->exists()) {
            return self::SUCCESS; // already done today
        }

        $r = $service->check($day);

        DB::table('activity_attendance_checks')->updateOrInsert(
            ['day' => $r['day']],
            [
                'checked_at'       => now(),
                'vehicles_checked' => $r['vehicles_checked'],
                'alerts_raised'    => $r['alerts_raised'],
                'summary'          => json_encode(['present' => $r['present'], 'skipped' => $r['skipped']]),
            ],
        );

        $this->info(sprintf(
            '[Activities] %s: %d vehicles checked, %d arrived, %d did not arrive (alerts). Skipped: %s',
            $r['day'], $r['vehicles_checked'], $r['present'], $r['alerts_raised'], json_encode($r['skipped']),
        ));
        foreach ($r['alerts'] as $a) {
            $this->line("  - {$a['plate_no']} did not arrive at \"{$a['activity']}\" (alert #{$a['alert_id']})");
        }

        return self::SUCCESS;
    }
}
