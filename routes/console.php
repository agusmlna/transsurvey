<?php
use Illuminate\Support\Facades\Schedule;

// Selang scheduler CSAT diatur lewat .env. Nilai di luar daftar jatuh ke default.
$csatCron = static function (string $key, int $default): string {
    $minutes = (int) config($key, $default);
    $minutes = in_array($minutes, [1, 2, 5, 10, 15, 20, 30, 60], true) ? $minutes : $default;

    return match ($minutes) {
        1 => '* * * * *',
        60 => '0 * * * *',
        default => '*/'.$minutes.' * * * *',
    };
};

Schedule::command('surveys:remind')->hourly()->withoutOverlapping();
Schedule::command('surveys:dispatch-pending')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('cxp:csat-send --send --only-autosend')
    ->cron($csatCron('cxp.csat.autosend_interval', 30))
    ->withoutOverlapping()
    ->when(fn () => (bool) config('cxp.csat.enabled'));
Schedule::command('cxp:csat-wa-status --limit=100')
    ->cron($csatCron('cxp.csat.wa_status_interval', 15))
    ->withoutOverlapping()
    ->when(fn () => (bool) config('cxp.csat.enabled'));