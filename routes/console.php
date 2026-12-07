<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Hourly MarketRadar catalog import.
// Hoster.kz cron: * * * * * php /path/to/artisan schedule:run >> /dev/null 2>&1
Schedule::command('netbazar:catalog-import')
    ->hourly()
    ->withoutOverlapping(30)
    ->runInBackground();

// SEO queue worker — processes queued GenerateProductSeoJob items every minute.
// Processes up to 5 jobs per tick (≈3 jobs/min at 20 s/job average).
// withoutOverlapping(7) prevents concurrent workers; 7-min fallback covers the
// 300 s job timeout + worker overhead if the process crashes without unlocking.
// Budget-limited jobs re-queue themselves to next day automatically (BudgetLimitException).
// Paused-batch jobs release themselves back (5 min delay) until owner resumes.
// SEO Autopilot daily cycle — fires at the minute matching run_time in autopilot_settings.
// everyMinute() is used because schedule:run is already called every minute by the cron.
// The closure is cheap (just reads settings + maybe dispatches 1 job).
Schedule::call(function () {
    try {
        if (!\App\Models\AutopilotSetting::isEnabled()) return;
        $time = \App\Models\AutopilotSetting::current()->run_time ?? '03:00';
        if (now()->format('H:i') !== $time) return;
        \App\Jobs\RunAutopilotCycleJob::dispatch();
    } catch (\Throwable) {}
})->everyMinute()->name('autopilot-daily-trigger')->withoutOverlapping(2);

// SEO Autopilot weekly report — fires on the configured day + time.
Schedule::call(function () {
    try {
        $s = \App\Models\AutopilotSetting::current();
        if (!$s->is_enabled || !$s->weekly_report_enabled) return;
        $dayMap = ['monday'=>1,'tuesday'=>2,'wednesday'=>3,'thursday'=>4,'friday'=>5,'saturday'=>6,'sunday'=>0];
        $targetDay = $dayMap[$s->weekly_report_day] ?? 0;
        if (now()->dayOfWeek !== $targetDay) return;
        if (now()->format('H:i') !== ($s->weekly_report_time ?? '03:00')) return;
        \App\Jobs\GenerateAutopilotReportJob::dispatch();
    } catch (\Throwable) {}
})->everyMinute()->name('autopilot-weekly-report-trigger')->withoutOverlapping(2);

// GSC incremental sync — runs daily at 02:00 to keep page/query/daily stats up to date.
// withoutOverlapping(60) prevents concurrent runs; runInBackground() avoids blocking schedule:run.
Schedule::command('gsc:sync-incremental')
    ->dailyAt('02:00')
    ->withoutOverlapping(60)
    ->runInBackground();

// Monthly ZIP report cleanup — keeps 4 latest, soft-deletes older files.
// Runs at 04:00 on the 1st of each month; withoutOverlapping(5) prevents double-runs.
Schedule::command('autopilot:prune-reports')
    ->monthlyOn(1, '04:00')
    ->withoutOverlapping(5)
    ->runInBackground()
    ->name('autopilot-report-prune');

Schedule::command('queue:work', [
    'database',
    '--stop-when-empty',
    '--max-jobs=5',
    '--max-time=55',
    '--queue=default',
    '--sleep=0',
    '--timeout=360',
])->everyMinute()
  ->withoutOverlapping(7)
  ->runInBackground();
