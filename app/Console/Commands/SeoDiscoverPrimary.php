<?php

namespace App\Console\Commands;

use App\Jobs\DiscoverProductsForPrimarySeoJob;
use App\Services\Seo\PrimarySeoPipelineService;
use Illuminate\Console\Command;

class SeoDiscoverPrimary extends Command
{
    protected $signature   = 'seo:discover-primary {--auto : Mark run as auto-triggered}';
    protected $description = 'Discover products needing primary SEO and dispatch generation jobs';

    public function handle(PrimarySeoPipelineService $service): int
    {
        $isAuto = (bool) $this->option('auto');
        $this->info('Starting primary SEO discovery...');

        $run = $service->runDiscovery($isAuto);

        $this->info("Status: {$run->status}");
        $this->info("Found: {$run->found}, Dispatched: {$run->dispatched}, Skipped: {$run->skipped}");

        if ($run->error_message) {
            $this->error($run->error_message);
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
