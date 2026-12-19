<?php

namespace App\Jobs;

use App\Services\Gsc\SitemapSubmissionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SubmitSitemapToGscJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 30;

    public function __construct(
        public readonly bool   $isAuto = false,
        public readonly string $sitemapUrl = '',
    ) {}

    public function handle(SitemapSubmissionService $service): void
    {
        if ($this->sitemapUrl) {
            $service->submitUrl($this->sitemapUrl, $this->isAuto);
        } else {
            $service->submitIndex($this->isAuto);
        }
    }

    public function uniqueId(): string
    {
        return 'sitemap-submit-' . today()->toDateString();
    }
}
