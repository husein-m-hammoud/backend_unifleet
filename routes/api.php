<?php

use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\AlertController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DiagnosticsController;
use App\Http\Controllers\Api\DriverController;
use App\Http\Controllers\Api\GeofenceController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\SiteController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VehicleController;
use App\Http\Controllers\Api\VehicleDetailsController;
use App\Http\Controllers\Api\ZoneController;
use App\Http\Controllers\Api\ZoneTripController;
use Illuminate\Support\Facades\Route;

// ─── Public ──────────────────────────────────────────────────────────────────
// These three are the only unauthenticated write endpoints, so they carry their
// own tight limits (defined in AppServiceProvider) on top of the group's: login
// is otherwise an unlimited password oracle, and the password routes each send a
// real email. 429s here are expected and safe.
Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])
        ->middleware('throttle:login');
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:password');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:password');
});

// Unauthenticated health check for an external uptime monitor. Terse by design;
// pass OPS_HEALTH_TOKEN (?token= or X-Health-Token) for the full report.
// Returns 503 when a check fails so monitors alert on it.
Route::get('health', [DiagnosticsController::class, 'health']);

// ─── Authenticated ────────────────────────────────────────────────────────────
Route::middleware(['auth:sanctum', \App\Http\Middleware\RefreshSafeeToken::class])->group(function () {

    // Auth
    Route::prefix('auth')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me',     [AuthController::class, 'me']);
        // Self-service password change, open to every role. Carries its own
        // tight limit on top of the group's: the current-password check is a
        // guessing oracle for a stolen token, and 300/min would be too generous.
        Route::post('password', [AuthController::class, 'changePassword'])
            ->middleware('throttle:password-change');
    });

    // Dashboard
    Route::get('dashboard', [DashboardController::class, 'index']);

    // Vehicles
    Route::prefix('vehicles')->group(function () {
        Route::get('/',           [VehicleController::class, 'index']);
        Route::get('live',        [VehicleController::class, 'live']);       // for Google Maps
        Route::get('fuel',        [VehicleController::class, 'fuelOverview'])->middleware('page:fuel'); // fleet fuel overview (page-gated)
        Route::get('device-conflicts', [VehicleController::class, 'deviceConflicts']); // duplicate tracker detection
        Route::get('{id}',        [VehicleController::class, 'show']);
        Route::get('{id}/positions', [VehicleController::class, 'positions']); // path history
        Route::get('{id}/trips',  [VehicleController::class, 'trips']);
        Route::get('{id}/trips/{tripId}/path', [VehicleController::class, 'tripPath']); // full GPS trace
        Route::get('{id}/fuel',   [VehicleController::class, 'fuel']);
        Route::get('{id}/zones',  [ZoneController::class, 'vehicleZones']);   // assigned zones
        Route::put('{id}/zones',  [ZoneController::class, 'setVehicleZones']); // assign (admin)
        Route::get('{id}/zone-log', [ZoneController::class, 'vehicleZoneLog']); // assignment history
        Route::put('{id}/details',  [VehicleDetailsController::class, 'update'])->whereNumber('id'); // door no / ownership / status (canEditVehicles)
        Route::get('{id}/detail-log', [VehicleDetailsController::class, 'log'])->whereNumber('id');
        Route::delete('{id}',     [VehicleController::class, 'destroy'])->whereNumber('id'); // manager-only, no-signal only
    });

    // Drivers
    Route::prefix('drivers')->group(function () {
        Route::get('/',          [DriverController::class, 'index']);
        Route::get('{id}',       [DriverController::class, 'show']);
        Route::get('{id}/trips', [DriverController::class, 'trips']);
    });

    // Sites (for map filter)
    Route::get('sites', [SiteController::class, 'index']);

    // Geofences (for map overlays)
    Route::get('geofences', [GeofenceController::class, 'index']);

    // Canonical zones & sites management (name-based). Specific paths before {id}.
    Route::get('zones/sites',        [ZoneController::class, 'sites']);
    Route::post('zones/sites',       [ZoneController::class, 'storeSite']);
    Route::post('zones/import',      [ZoneController::class, 'import']);
    Route::put('zones/sites/{siteId}', [ZoneController::class, 'updateSite'])->whereNumber('siteId');
    Route::get('zones/{id}/contacts', [ContactController::class, 'zoneContacts'])->whereNumber('id');
    Route::get('zones',              [ZoneController::class, 'index']);
    Route::post('zones',             [ZoneController::class, 'storeZone']);
    Route::put('zones/{id}',         [ZoneController::class, 'update'])->whereNumber('id');

    // Activities: named job in one zone with a set of vehicles. Reads for
    // managers + support, writes managers only (enforced in the controller).
    Route::get('activities',         [ActivityController::class, 'index']);
    Route::post('activities',        [ActivityController::class, 'store']);
    Route::put('activities/{id}',    [ActivityController::class, 'update'])->whereNumber('id');
    Route::delete('activities/{id}', [ActivityController::class, 'destroy'])->whereNumber('id');

    // Planned zone-to-zone trips (page-gated; writes need canEditVehicles,
    // enforced in the controller). Specific paths before {id}.
    Route::middleware('page:trips')->group(function () {
        Route::get('zone-trips',                    [ZoneTripController::class, 'index']);
        Route::get('zone-trips/where/{vehicleId}',  [ZoneTripController::class, 'where'])->whereNumber('vehicleId');
        Route::post('zone-trips',                   [ZoneTripController::class, 'store']);
        Route::post('zone-trips/refresh',           [ZoneTripController::class, 'refresh']);
        Route::post('zone-trips/{id}/cancel',       [ZoneTripController::class, 'cancel'])->whereNumber('id');
        Route::get('zone-trips/{id}/path',          [ZoneTripController::class, 'path'])->whereNumber('id');
    });

    // Zone responsibles / contacts. Writes are manager-only; `manager:read` lets a
    // support account read the list (safe methods only - see EnsureManager).
    Route::middleware('manager:read')->group(function () {
        Route::get('contacts',        [ContactController::class, 'index']);
        Route::post('contacts',       [ContactController::class, 'store']);
        Route::put('contacts/{id}',   [ContactController::class, 'update'])->whereNumber('id');
        Route::delete('contacts/{id}', [ContactController::class, 'destroy'])->whereNumber('id');
    });

    // User management. Writes are manager-only - enforced by middleware AND
    // controller. `manager:read` admits support for the GET only.
    Route::middleware('manager:read')->group(function () {
        Route::get('users',        [UserController::class, 'index']);
        Route::post('users',       [UserController::class, 'store']);
        Route::put('users/{id}',   [UserController::class, 'update'])->whereNumber('id');
        Route::post('users/{id}/password', [UserController::class, 'changePassword'])->whereNumber('id');
        Route::delete('users/{id}', [UserController::class, 'destroy'])->whereNumber('id');
    });

    // Alerts
    Route::get('alerts', [AlertController::class, 'index']);
    Route::post('alerts/resolve-all', [AlertController::class, 'resolveAll']);
    Route::post('alerts/{id}/resolve', [AlertController::class, 'resolve'])->whereNumber('id');

    // AI Insights (deterministic analytics — no external LLM, no recurring cost)
    Route::get('analytics/insights', [AnalyticsController::class, 'insights'])->middleware('page:ai');

    // Operational heatmap (contract §3.5) — GPS density cells, page-gated.
    Route::get('analytics/heatmap', [AnalyticsController::class, 'heatmap'])->middleware('page:heatmap');

    // Reports (page-gated: scoped users need the 'reports' grant)
    Route::middleware('page:reports')->group(function () {
        Route::get('reports',       [ReportController::class, 'index']);
        Route::post('reports',      [ReportController::class, 'store']);
        Route::get('reports/{id}',  [ReportController::class, 'show'])->whereNumber('id');
    });

    // Diagnostics / System page — owner, plus support for reads only. Exposes
    // log contents, config state and provider failure history, so it is gated by
    // role, not by the absence of a nav link. `owner:read` keeps POST
    // test-alert owner-only while opening the three GETs to support.
    Route::middleware('owner:read')->prefix('admin/diagnostics')->group(function () {
        Route::get('/',           [DiagnosticsController::class, 'index']);
        Route::get('logs',        [DiagnosticsController::class, 'logs']);
        Route::get('failures',    [DiagnosticsController::class, 'failures']);
        Route::post('test-alert', [DiagnosticsController::class, 'testAlert']);
    });

    // Settings
    Route::prefix('settings')->group(function () {
        Route::get('/',                    [SettingController::class, 'index']);
        Route::get('changelog',            [SettingController::class, 'changelog']);
        // Per-type idle thresholds — before the {key} catch-all so they aren't
        // swallowed by PUT settings/{key}.
        Route::get('idle-thresholds',      [SettingController::class, 'idleThresholds']);
        Route::get('speed-limits',         [SettingController::class, 'speedLimits']);
        Route::get('email-events',         [SettingController::class, 'emailEvents']);
        Route::get('vehicle-fields',       [VehicleDetailsController::class, 'sources']);
        Route::get('{key}/changelog',      [SettingController::class, 'changelog']);
        // Writes are manager-only. Reads stay open — thresholds are read app-wide
        // (dashboard, fuel, alerts, map) to hydrate client-side status logic.
        Route::middleware('manager')->group(function () {
            Route::put('idle-thresholds',  [SettingController::class, 'updateIdleThresholds']);
            Route::put('speed-limits',     [SettingController::class, 'updateSpeedLimits']);
            Route::put('email-events',     [SettingController::class, 'updateEmailEvents']);
            Route::put('vehicle-fields',   [VehicleDetailsController::class, 'updateSources']);
            Route::put('{key}',            [SettingController::class, 'update']);
        });
    });
});
