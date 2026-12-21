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

// Primary SEO discovery — dispatches GenerateProductSeoJob for products without SEO.
// Runs once daily at 00:30. The job itself respects daily_primary_limit from settings.
// withoutOverlapping(10) prevents double-runs if the previous cycle hangs.
Schedule::call(function () {
    try {
        $s = \App\Models\AutopilotSetting::current();
        if (!$s->primary_seo_enabled) return;
        \App\Jobs\DiscoverProductsForPrimarySeoJob::dispatch(true);
    } catch (\Throwable) {}
})->dailyAt('00:30')
  ->name('primary-seo-discovery-trigger')
  ->withoutOverlapping(10);

// New product detection — hourly scan for products imported in the last 2 hours.
// Runs only when new_products_enabled is set.
Schedule::call(function () {
    try {
        $s = \App\Models\AutopilotSetting::current();
        if (!$s->new_products_enabled) return;
        \App\Jobs\DetectNewProductsJob::dispatch();
    } catch (\Throwable) {}
})->hourly()
  ->name('new-product-seo-trigger')
  ->withoutOverlapping(5);

// Technical SEO audit — daily at the configured time (default 04:00).
Schedule::call(function () {
    try {
        $s = \App\Models\AutopilotSetting::current();
        $time = $s->tech_audit_time ?? '04:00';
        if (now()->format('H:i') !== $time) return;
        \App\Jobs\RunTechnicalSeoAuditJob::dispatch(true);
    } catch (\Throwable) {}
})->everyMinute()
  ->name('tech-seo-audit-trigger')
  ->withoutOverlapping(2);

Schedule::call(function () {
    \App\Http\Controllers\SitemapController::forgetProductCache();
    \Illuminate\Support\Facades\Cache::put('seo-sitemap-seen',now()->toDateTimeString(),now()->addDays(2));
})->everyMinute()->name('seo-sitemap-refresh')
    ->when(fn () => now()->format('H:i') === substr(\App\Models\AutopilotSetting::current()->sitemap_update_time ?? '01:00',0,5))
    ->withoutOverlapping(5);

// Sitemap submission to GSC — weekly on the configured day+time (default Monday 01:30).
Schedule::call(function () {
    try {
        $s = \App\Models\AutopilotSetting::current();
        if (!$s->sitemap_auto_submit) return;
        $dayMap    = ['monday'=>1,'tuesday'=>2,'wednesday'=>3,'thursday'=>4,'friday'=>5,'saturday'=>6,'sunday'=>0];
        $targetDay = $dayMap[$s->sitemap_submit_day ?? 'monday'] ?? 1;
        if (now()->dayOfWeek !== $targetDay) return;
        if (now()->format('H:i') !== ($s->sitemap_submit_time ?? '01:30')) return;
        \App\Jobs\SubmitSitemapToGscJob::dispatch(true);
    } catch (\Throwable) {}
})->everyMinute()
  ->name('sitemap-submit-trigger')
  ->withoutOverlapping(2);

// Stale SEO job recovery — hourly check for truly abandoned batches.
// A batch is only marked failed when it has had NO activity for ≥ 2 hours AND
// is not still making progress (last_activity_at guards against falsely failing
// large batches that simply take longer than 2 hours — D03/NB-SEO-09).
Schedule::call(function () {
    try {
        // A batch is "stuck" when: running, started ≥2 h ago, AND no job activity for ≥2 h.
        // Batches that are actively processing (last_activity_at recent) are left alone.
        $stale = \App\Models\SeoGenerationBatch::where('status', 'running')
            ->where('started_at', '<', now()->subHours(2))
            ->where(function ($q) {
                $q->whereNull('last_activity_at')
                  ->orWhere('last_activity_at', '<', now()->subHours(2));
            })
            ->get();

        foreach ($stale as $batch) {
            $done = $batch->success_count + $batch->error_count + $batch->skipped_count;
            if ($batch->total_items > 0 && $done >= $batch->total_items) {
                // All items accounted for — completion check was missed; repair it.
                $batch->update([
                    'status'       => $batch->success_count > 0 ? 'completed' : 'failed',
                    'completed_at' => now(),
                ]);
            } else {
                // Genuinely orphaned — no queue activity and items still pending.
                $batch->update(['status' => 'failed']);
            }
        }

        // Also reset primary discovery runs stuck running
        \App\Models\PrimarySeodiscoveryRun::where('status', 'running')
            ->where('started_at', '<', now()->subHours(2))
            ->update(['status' => 'failed', 'error_message' => 'Автоматически завершено: зависание > 2 ч.']);
    } catch (\Throwable) {}
})->hourly()
  ->name('seo-stale-job-recovery')
  ->withoutOverlapping(5);

// Manual category SEO discovery — daily at 00:45, after the primary product pipeline.
// Finds active manual categories without published SEO and queues generation jobs.
// Only runs when manual_cat_seo_enabled is set in autopilot settings.
Schedule::call(function () {
    try {
        $s = \App\Models\AutopilotSetting::current();
        if (!($s->manual_cat_seo_enabled ?? false)) return;
        \App\Jobs\DiscoverManualCategoriesForSeoJob::dispatch(true);
    } catch (\Throwable) {}
})->dailyAt('00:45')
  ->name('manual-category-seo-discovery-trigger')
  ->withoutOverlapping(10);

Schedule::job(new \App\Jobs\DiscoverKaspiCategoriesForSeoJob(true))
    ->dailyAt('00:55')->name('kaspi-category-seo-discovery-trigger')
    ->when(fn () => (bool) \App\Models\AutopilotSetting::current()->kaspi_cat_seo_enabled)
    ->withoutOverlapping(10);

Schedule::call(function () {
    if (config('queue.default') === 'sync' || \Illuminate\Support\Facades\Cache::has('seo-http-backoff')) return;
    foreach (\Illuminate\Support\Facades\DB::table('seo_crawls')->where('state','running')
        ->where('updated_at','<',now()->subMinutes(5))->pluck('id') as $id) {
        \App\Jobs\CheckSeoPages::dispatch($id);
    }
})->everyFiveMinutes()->name('seo-audit-resume')->withoutOverlapping(5);

Schedule::call(function () {
    \Illuminate\Support\Facades\Cache::put('seo-scheduler-seen',now()->toDateTimeString(),now()->addMinutes(15));
    if (config('queue.default') !== 'sync') \App\Jobs\SeoWorkerHeartbeat::dispatch();
})->everyFiveMinutes()->name('seo-heartbeat')->withoutOverlapping(5);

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
