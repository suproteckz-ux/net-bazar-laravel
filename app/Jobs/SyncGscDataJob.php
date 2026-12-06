<?php

namespace App\Jobs;

use App\Models\GscSetting;
use App\Services\Gsc\GscSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncGscDataJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int    $timeout  = 300;
    public int    $tries    = 2;

    public function __construct(
        private int    $settingId,
        private string $type = 'incremental',
    ) {}

    public function handle(GscSyncService $sync): void
    {
        $setting = GscSetting::findOrFail($this->settingId);

        if ($this->type === 'initial') {
            $sync->runInitialSync($setting);
        } else {
            $sync->runIncrementalSync($setting);
        }
    }
}
