<?php

namespace Tests\Feature;

use App\Models\SeoGenerationBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression tests for SeoGenerationBatch status transitions.
 * Covers BUG-02 / NB-SEO-08: batch stuck at 'paused' instead of 'completed'.
 */
class SeoGenerationBatchTest extends TestCase
{
    use RefreshDatabase;

    private function makeBatch(array $overrides = []): SeoGenerationBatch
    {
        return SeoGenerationBatch::create(array_merge([
            'type'            => 'primary_pipeline',
            'status'          => 'running',
            'pilot_limit'     => null,
            'total_items'     => 3,
            'success_count'   => 0,
            'error_count'     => 0,
            'skipped_count'   => 0,
            'actual_cost_usd' => 0,
            'started_at'      => now(),
        ], $overrides));
    }

    // ─── Completion without pilot limit ──────────────────────────────

    public function test_batch_completes_when_all_items_succeed(): void
    {
        $batch = $this->makeBatch(['total_items' => 3]);

        $batch->incrementSuccess();
        $batch->incrementSuccess();
        $batch->incrementSuccess();

        $fresh = $batch->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertNotNull($fresh->completed_at);
    }

    public function test_batch_completes_on_mixed_success_error_skipped(): void
    {
        $batch = $this->makeBatch(['total_items' => 3]);

        $batch->incrementSuccess();
        $batch->incrementError();
        $batch->incrementSkipped();

        $this->assertSame('completed', $batch->fresh()->status);
    }

    public function test_batch_marks_failed_when_no_successes(): void
    {
        $batch = $this->makeBatch(['total_items' => 2]);

        $batch->incrementError();
        $batch->incrementError();

        $this->assertSame('failed', $batch->fresh()->status);
    }

    // ─── BUG-02 regression: pilot_limit == total_items ───────────────

    /**
     * Before the fix, checkPilotLimit() ran before checkCompletion():
     * the last item set status = 'paused', then checkCompletion() bailed
     * because status != 'running'.  Every finished auto-batch ended as
     * 'Пауза (пилот)' instead of 'Завершено'.
     */
    public function test_batch_completes_not_pauses_when_pilot_limit_equals_total_items(): void
    {
        $batch = $this->makeBatch([
            'total_items'  => 3,
            'pilot_limit'  => 3,   // equal to total — was the production scenario
        ]);

        $batch->incrementSuccess();
        $batch->incrementSuccess();
        $batch->incrementSuccess(); // last item

        $fresh = $batch->fresh();
        $this->assertSame(
            'completed',
            $fresh->status,
            'Batch must be completed, not paused, when all items succeeded'
        );
    }

    /**
     * When pilot_limit is LESS than total_items, the batch should pause
     * after pilot_limit successes (this is the legitimate pilot-mode feature).
     */
    public function test_batch_pauses_at_pilot_limit_when_items_remain(): void
    {
        $batch = $this->makeBatch([
            'total_items' => 5,
            'pilot_limit' => 2,   // pause after 2, not all done
        ]);

        $batch->incrementSuccess(); // 1
        $batch->incrementSuccess(); // 2 → triggers pilot pause

        $fresh = $batch->fresh();
        $this->assertSame('paused', $fresh->status,
            'Batch must pause at pilot_limit when items remain');
    }

    // ─── repairStuck ──────────────────────────────────────────────────

    public function test_repair_stuck_fixes_paused_fully_done_batch(): void
    {
        $batch = SeoGenerationBatch::create([
            'type'            => 'primary_pipeline',
            'status'          => 'paused',
            'pilot_limit'     => 3,
            'total_items'     => 3,
            'success_count'   => 3,
            'error_count'     => 0,
            'skipped_count'   => 0,
            'actual_cost_usd' => 0,
            'started_at'      => now()->subHour(),
        ]);

        $count = SeoGenerationBatch::repairStuck();

        $this->assertSame(1, $count);
        $this->assertSame('completed', $batch->fresh()->status);
    }

    public function test_repair_stuck_leaves_legitimate_pauses_alone(): void
    {
        $batch = SeoGenerationBatch::create([
            'type'            => 'primary_pipeline',
            'status'          => 'paused',
            'pilot_limit'     => 2,
            'total_items'     => 5,
            'success_count'   => 2,  // 2 done, 3 remaining → legitimate pause
            'error_count'     => 0,
            'skipped_count'   => 0,
            'actual_cost_usd' => 0,
            'started_at'      => now()->subHour(),
        ]);

        $count = SeoGenerationBatch::repairStuck();

        $this->assertSame(0, $count);
        $this->assertSame('paused', $batch->fresh()->status);
    }

    public function test_repair_stuck_returns_zero_when_nothing_to_fix(): void
    {
        $this->assertSame(0, SeoGenerationBatch::repairStuck());
    }

    // ─── progressPercent ─────────────────────────────────────────────

    public function test_progress_percent_calculates_correctly(): void
    {
        $batch = $this->makeBatch([
            'total_items'   => 4,
            'success_count' => 1,
            'error_count'   => 1,
            'skipped_count' => 0,
        ]);
        $this->assertSame(50, $batch->progressPercent());
    }

    public function test_progress_percent_returns_zero_for_empty_batch(): void
    {
        $batch = $this->makeBatch(['total_items' => 0]);
        $this->assertSame(0, $batch->progressPercent());
    }
}
