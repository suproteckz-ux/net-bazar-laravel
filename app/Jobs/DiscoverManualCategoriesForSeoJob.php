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

class DiscoverManualCategoriesForSeoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 300;

    public function __construct(public readonly bool $isAuto = false) {}

    public function handle(PrimarySeoPipelineService $service): void
    {
        if ($this->isAuto && !($this->setting()->manual_cat_seo_enabled ?? false)) {
            return;
        }

        $run = $service->runManualCategoryDiscovery($this->isAuto);

        Log::info('DiscoverManualCategoriesForSeoJob finished', [
            'run_id'     => $run->id,
            'found'      => $run->found,
            'dispatched' => $run->dispatched,
            'status'     => $run->status,
        ]);
    }

    public function uniqueId(): string
    {
        return 'manual-cat-seo-discovery-' . today()->toDateString();
    }

    private function setting(): AutopilotSetting
    {
        return AutopilotSetting::current();
    }
}
