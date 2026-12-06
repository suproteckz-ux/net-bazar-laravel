<?php

namespace App\Console\Commands;

use App\Models\GscSetting;
use App\Services\Gsc\GscApiClient;
use App\Services\Gsc\GscAuthService;
use App\Services\Gsc\GscSyncService;
use App\Services\Gsc\GscUrlResolver;
use Illuminate\Console\Command;

/**
 * Recovers the gsc_page_query_stats dataset (page × query granularity).
 * This dataset was not populated during the initial sync because GscSyncService
 * did not include the ['date','page','query'] dimension combination.
 *
 * Usage:
 *   php artisan gsc:sync-page-queries              # last 16 months, active GSC setting
 *   php artisan gsc:sync-page-queries --months=3   # last 3 months only
 *   php artisan gsc:sync-page-queries --setting-id=1
 */
class GscSyncPageQueries extends Command
{
    protected $signature = 'gsc:sync-page-queries
                            {--setting-id= : ID of the gsc_settings row (defaults to active)}
                            {--months=16   : Number of months of history to import}';

    protected $description = 'Import or recover gsc_page_query_stats (page × query dimension combination)';

    public function handle(GscSyncService $sync): int
    {
        $settingId = $this->option('setting-id');
        $months    = (int) $this->option('months');

        $setting = $settingId
            ? GscSetting::find($settingId)
            : GscSetting::active();

        if (!$setting) {
            $this->error('No active GSC setting found. Use --setting-id to specify one.');
            return self::FAILURE;
        }

        $this->info("GSC setting: #{$setting->id} — {$setting->site_url}");
        $this->info("Importing page+query data for last {$months} months…");

        $log = $sync->runPageQuerySync($setting, $months);

        if ($log->status === 'completed') {
            $this->info("Done. {$log->rows_imported} rows imported.");
            return self::SUCCESS;
        }

        $this->error("Sync failed: {$log->error_message}");
        return self::FAILURE;
    }
}
