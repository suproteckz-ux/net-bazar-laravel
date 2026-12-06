<?php

namespace App\Jobs;

use App\Exceptions\BatchCancelledException;
use App\Exceptions\BudgetLimitException;
use App\Models\KaspiCategoryOverride;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GenerateCategorySeoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    // 300s = 3× 90s API timeout + 30s buffer; queue worker must run with --timeout >= 360
    public int $timeout = 300;

    public function __construct(
        public readonly string $categoryId,
        public readonly bool   $overwritePublished = false,
        public readonly ?int   $batchId = null,
    ) {}

    public function handle(SeoGenerationService $seoGen): void
    {
        if ($this->batchId) {
            $batchStatus = SeoGenerationBatch::where('id', $this->batchId)->value('status');
            if ($batchStatus === 'cancelled') {
                $this->updateBatch('skipped');
                return;
            }
            if ($batchStatus === 'paused') {
                $this->release(300);
                return;
            }
        }

        $override = KaspiCategoryOverride::where('category_id', $this->categoryId)->first();

        // Skip when published SEO exists and overwrite not forced
        if (!$this->overwritePublished
            && $override
            && $override->seo_status === 'published'
            && !empty($override->seo_title)
        ) {
            Log::info("GenerateCategorySeoJob: skipped complete published SEO for category {$this->categoryId}");
            $this->updateBatch('skipped');
            return;
        }

        $batchId     = $this->batchId;
        $cancelCheck = $batchId
            ? fn() => SeoGenerationBatch::where('id', $batchId)->value('status') === 'cancelled'
            : null;

        try {
            $seoGen->generateForCategory($this->categoryId, $this->overwritePublished, $cancelCheck);
            $this->updateBatch('success');
            $this->updateBatchCost();
        } catch (BatchCancelledException $e) {
            Log::info("GenerateCategorySeoJob: batch cancelled mid-generation for category {$this->categoryId}");
            $this->updateBatch('skipped');
        } catch (BudgetLimitException $e) {
            Log::info("GenerateCategorySeoJob: budget limit hit for category {$this->categoryId}, re-queuing for tomorrow");
            $this->delete();
            static::dispatch($this->categoryId, $this->overwritePublished, $this->batchId)
                ->delay(now()->addDay()->startOfDay()->addMinutes(rand(1, 60)));
        } catch (\Throwable $e) {
            Log::error("GenerateCategorySeoJob failed: {$this->categoryId}", ['error' => $e->getMessage()]);
            $this->updateBatch('error');
            $this->fail($e);
        }
    }

    public function uniqueId(): string
    {
        return 'seo-category-' . $this->categoryId;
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
        }
    }

    private function updateBatchCost(): void
    {
        if (!$this->batchId) {
            return;
        }
        try {
            $cost = DB::table('ai_usage_logs')
                ->where('entity_type', 'category')
                ->where('entity_id', 'like', 'category-' . $this->categoryId . '%')
                ->where('status', 'success')
                ->where('created_at', '>=', now()->subMinutes(5))
                ->orderByDesc('created_at')
                ->value('cost_usd') ?? 0;
            if ($cost > 0) {
                SeoGenerationBatch::where('id', $this->batchId)
                    ->increment('actual_cost_usd', (float) $cost);
            }
        } catch (\Throwable) {
        }
    }
}
