<?php

namespace App\Jobs;

use App\Exceptions\BatchCancelledException;
use App\Exceptions\BudgetLimitException;
use App\Models\ProductSeoOverride;
use App\Models\SeoGenerationBatch;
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
    // 300s = 3× 90s API timeout + 30s buffer; queue worker must run with --timeout >= 360
    public int $timeout = 300;

    public function __construct(
        public readonly string $sku,
        public readonly bool   $overwritePublished = false,
        public readonly ?int   $batchId = null,
    ) {}

    public function handle(SeoGenerationService $seoGen): void
    {
        // Check for batch cancellation / pause before doing any work
        if ($this->batchId) {
            $batchStatus = SeoGenerationBatch::where('id', $this->batchId)->value('status');
            if ($batchStatus === 'cancelled') {
                $this->updateBatch('skipped');
                return;
            }
            if ($batchStatus === 'paused') {
                // Pilot limit reached — release back to queue; check again when batch is resumed
                $this->release(300);
                return;
            }
        }

        $existing = ProductSeoOverride::find($this->sku);

        // Skip products with COMPLETE published SEO when not forced
        if (!$this->overwritePublished && $existing?->status === 'published' && $existing->isComplete()) {
            Log::info("GenerateProductSeoJob: skipped complete published SEO for {$this->sku}");
            $this->updateBatch('skipped');
            return;
        }

        // For published but INCOMPLETE SEO, allow overwriting so mass generation improves it.
        // The service's default protection would throw for published+manual; override that here
        // because incomplete published SEO still needs improvement.
        $effectiveOverwrite = $this->overwritePublished
            || ($existing?->status === 'published' && !$existing->isComplete());

        // Build a cancel check closure that queries the batch status before each API call
        $batchId = $this->batchId;
        $cancelCheck = $batchId
            ? fn() => SeoGenerationBatch::where('id', $batchId)->value('status') === 'cancelled'
            : null;

        try {
            $seoGen->generateForSku($this->sku, $effectiveOverwrite, $cancelCheck);
            $this->updateBatch('success');
            $this->updateBatchCost();
        } catch (BatchCancelledException $e) {
            // Batch was cancelled mid-generation (detected before an API retry)
            Log::info("GenerateProductSeoJob: batch cancelled mid-generation for {$this->sku}");
            $this->updateBatch('skipped');
        } catch (BudgetLimitException $e) {
            // Daily spend limit reached — delete this attempt and re-queue at next day start.
            // Stagger re-schedule by 1–60 min after midnight to avoid a thundering herd.
            Log::info("GenerateProductSeoJob: budget limit hit for {$this->sku}, re-queuing for tomorrow");
            $this->delete();
            static::dispatch($this->sku, $this->overwritePublished, $this->batchId)
                ->delay(now()->addDay()->startOfDay()->addMinutes(rand(1, 60)));
        } catch (\Throwable $e) {
            Log::error("GenerateProductSeoJob failed: {$this->sku}", ['error' => $e->getMessage()]);
            $this->updateBatch('error');
            $this->fail($e);
        }
    }

    public function uniqueId(): string
    {
        return 'seo-generate-' . $this->sku;
    }

    private function updateBatch(string $result): void
    {
        if (!$this->batchId) {
            return;
        }
        try {
            $batch = SeoGenerationBatch::find($this->batchId);
            if (!$batch) {
                return;
            }
            match ($result) {
                'success' => $batch->incrementSuccess(),
                'skipped' => $batch->incrementSkipped(),
                default   => $batch->incrementError(),
            };
        } catch (\Throwable) {
            // Non-fatal: batch tracking failure must not stop generation
        }
    }

    private function updateBatchCost(): void
    {
        if (!$this->batchId) {
            return;
        }
        try {
            $cost = \Illuminate\Support\Facades\DB::table('ai_usage_logs')
                ->where('entity_type', 'product')
                ->where('entity_id', $this->sku)
                ->where('status', 'success')
                ->where('created_at', '>=', now()->subMinutes(5))
                ->orderByDesc('created_at')
                ->value('cost_usd') ?? 0;
            if ($cost > 0) {
                SeoGenerationBatch::where('id', $this->batchId)
                    ->increment('actual_cost_usd', (float) $cost);
            }
        } catch (\Throwable) {
            // Non-fatal: cost tracking failure must not stop generation
        }
    }
}
