<?php

namespace App\Jobs;

use App\Services\Seo\TechnicalSeoAuditService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RunTechnicalSeoAuditJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 120;

    public function __construct(public readonly bool $isAuto = false) {}

    public function handle(TechnicalSeoAuditService $service): void
    {
        $service->run($this->isAuto);
        if (config('queue.default') !== 'sync' && (!$this->isAuto || \App\Models\AutopilotSetting::current()->audit_extended)) app(\App\Services\Seo\PageAudit::class)->start(false);
    }

    public function uniqueId(): string
    {
        return 'tech-seo-audit-' . today()->toDateString();
    }
}
