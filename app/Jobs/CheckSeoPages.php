<?php

namespace App\Jobs;

use App\Services\Seo\PageAudit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class CheckSeoPages implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 150;

    public function __construct(public int $crawlId) {}

    public function handle(PageAudit $audit): void
    {
        $audit->step($this->crawlId);
    }
}
