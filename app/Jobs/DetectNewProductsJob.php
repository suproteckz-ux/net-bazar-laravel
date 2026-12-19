<?php

namespace App\Jobs;

use App\Models\AutopilotSetting;
use App\Services\Seo\PrimarySeoPipelineService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class DetectNewProductsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 120;

    public function handle(PrimarySeoPipelineService $service): void
    {
        if (!AutopilotSetting::current()->new_products_enabled) {
            return;
        }

        $run = $service->runNewProductDetection();

        if ($run->dispatched > 0) {
            Log::info('DetectNewProductsJob: new products enqueued', [
                'found' => $run->found, 'dispatched' => $run->dispatched,
            ]);
        }
    }
}
