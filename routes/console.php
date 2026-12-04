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
