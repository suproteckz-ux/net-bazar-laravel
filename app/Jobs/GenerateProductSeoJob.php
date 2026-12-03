<?php

namespace App\Jobs;

use App\Services\Seo\SeoGenerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class GenerateProductSeoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 60;

    public function __construct(
        public readonly string $sku,
        public readonly bool   $overwritePublished = false,
    ) {}

    public function handle(SeoGenerationService $seoGen): void
    {
        try {
            $seoGen->generateForSku($this->sku, $this->overwritePublished);
        } catch (\Throwable $e) {
            Log::error("GenerateProductSeoJob failed: {$this->sku}", ['error' => $e->getMessage()]);
            $this->fail($e);
        }
    }

    public function uniqueId(): string
    {
        return 'seo-generate-' . $this->sku;
    }
}
