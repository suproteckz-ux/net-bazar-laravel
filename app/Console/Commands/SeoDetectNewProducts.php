<?php

namespace App\Console\Commands;

use App\Services\Seo\PrimarySeoPipelineService;
use Illuminate\Console\Command;

class SeoDetectNewProducts extends Command
{
    protected $signature   = 'seo:detect-new-products';
    protected $description = 'Detect newly imported products without SEO and enqueue generation';

    public function handle(PrimarySeoPipelineService $service): int
    {
        $run = $service->runNewProductDetection();

        $this->info("Status: {$run->status}");
        $this->info("Found: {$run->found}, Dispatched: {$run->dispatched}");

        return $run->status === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
