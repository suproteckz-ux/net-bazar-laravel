<?php

namespace App\Jobs;

use App\Exceptions\BatchCancelledException;
use App\Exceptions\BudgetLimitException;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GenerateManualCategorySeoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 300;

    public function __construct(
        public readonly int  $categoryId,
        public readonly bool $overwritePublished = false,
        public readonly ?int $batchId = null,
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

        $batchId     = $this->batchId;
        $cancelCheck = $batchId
            ? fn() => SeoGenerationBatch::where('id', $batchId)->value('status') === 'cancelled'
            : null;

        try {
            $seoGen->generateForManualCategory($this->categoryId, $this->overwritePublished, $cancelCheck);
            $this->updateBatch('success');
            $this->updateBatchCost();
        } catch (BatchCancelledException $e) {
            Log::info("GenerateManualCategorySeoJob: batch cancelled for category {$this->categoryId}");
            $this->updateBatch('skipped');
        } catch (BudgetLimitException $e) {
            Log::info("GenerateManualCategorySeoJob: budget limit hit for category {$this->categoryId}, re-queuing");
            $this->delete();
            static::dispatch($this->categoryId, $this->overwritePublished, $this->batchId)
                ->delay(now()->addDay()->startOfDay()->addMinutes(rand(1, 60)));
        } catch (\Throwable $e) {
            Log::error("GenerateManualCategorySeoJob failed: {$this->categoryId}", ['error' => $e->getMessage()]);
            $this->updateBatch('error');
            $this->fail($e);
        }
    }

    public function uniqueId(): string
    {
        return 'seo-manual-cat-' . $this->categoryId;
    }

    private function updateBatch(string $result): void
    {
        if (!$this->batchId) return;
        try {
            $batch = SeoGenerationBatch::find($this->batchId);
            if (!$batch) return;
            match ($result) {
                'success' => $batch->incrementSuccess(),
                'skipped' => $batch->incrementSkipped(),
                default   => $batch->incrementError(),
            };
        } catch (\Throwable) {}
    }

    private function updateBatchCost(): void
    {
        if (!$this->batchId) return;
        try {
            // The AI provider logs entity_id as 'category-mc-{id}' (see OpenAiSeoProvider::generateCategorySeo).
            // A LIKE 'mc-{id}%' would miss the 'category-' prefix and match nothing.
            $cost = DB::table('ai_usage_logs')
                ->where('entity_type', 'category')
                ->where('entity_id', 'category-mc-' . $this->categoryId)
                ->where('status', 'success')
                ->where('created_at', '>=', now()->subMinutes(5))
                ->orderByDesc('created_at')
                ->value('cost_usd') ?? 0;
            if ($cost > 0) {
                SeoGenerationBatch::where('id', $this->batchId)
                    ->increment('actual_cost_usd', (float) $cost);
            }
        } catch (\Throwable) {}
    }
}
