<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoGenerationBatch extends Model
{
    protected $table = 'seo_generation_batches';

    protected $fillable = [
        'type', 'status',
        'total_items', 'pilot_limit', 'success_count', 'error_count', 'skipped_count',
        'estimated_cost_usd', 'actual_cost_usd',
        'filter_description', 'started_by',
        'started_at', 'completed_at', 'last_activity_at',
    ];

    protected $casts = [
        'started_at'          => 'datetime',
        'completed_at'        => 'datetime',
        'last_activity_at'    => 'datetime',
        'estimated_cost_usd'  => 'decimal:4',
        'actual_cost_usd'     => 'decimal:4',
    ];

    public function incrementSuccess(): void
    {
        static::where('id', $this->id)
            ->increment('success_count', 1, ['last_activity_at' => now()]);
        // checkCompletion MUST run before checkPilotLimit: when the last item
        // succeeds, completion fires and locks status = 'completed'; then
        // checkPilotLimit sees status != 'running' and returns without pausing.
        // The reverse order caused every fully-finished batch to end up as
        // 'paused' instead of 'completed' (BUG-02 / NB-SEO-08).
        $this->checkCompletion();
        $this->checkPilotLimit();
    }

    public function incrementError(): void
    {
        static::where('id', $this->id)
            ->increment('error_count', 1, ['last_activity_at' => now()]);
        $this->checkCompletion();
    }

    public function incrementSkipped(): void
    {
        static::where('id', $this->id)
            ->increment('skipped_count', 1, ['last_activity_at' => now()]);
        $this->checkCompletion();
    }

    public function progressPercent(): int
    {
        if ($this->total_items <= 0) {
            return 0;
        }
        $done = $this->success_count + $this->error_count + $this->skipped_count;
        return (int) round($done / $this->total_items * 100);
    }

    public function statusLabel(): string
    {
        return match($this->status) {
            'pending'   => 'Ожидание',
            'running'   => 'Выполняется',
            'paused'    => 'Пауза (пилот)',
            'completed' => 'Завершено',
            'failed'    => 'Ошибка',
            'cancelled' => 'Отменено',
            default     => $this->status,
        };
    }

    /**
     * Fix historical batches stuck at 'paused' because pilot_limit == total_items
     * (all items processed but completion never triggered — BUG-02 / NB-SEO-08).
     * Returns the number of batches repaired.
     */
    public static function repairStuck(): int
    {
        $repaired = 0;
        static::where('status', 'paused')
            ->get()
            ->each(function (self $batch) use (&$repaired) {
                $done = $batch->success_count + $batch->error_count + $batch->skipped_count;
                if ($batch->total_items > 0 && $done >= $batch->total_items) {
                    $batch->update([
                        'status'       => $batch->success_count > 0 ? 'completed' : 'failed',
                        'completed_at' => $batch->completed_at ?? now(),
                    ]);
                    $repaired++;
                }
            });
        return $repaired;
    }

    // After each success, check if the pilot_limit was reached and pause the batch.
    private function checkPilotLimit(): void
    {
        $fresh = static::find($this->id);
        if (!$fresh || $fresh->status !== 'running') {
            return;
        }
        $limit = (int) ($fresh->pilot_limit ?? 0);
        if ($limit > 0 && $fresh->success_count >= $limit) {
            static::where('id', $this->id)->update([
                'status' => 'paused',
            ]);
        }
    }

    private function checkCompletion(): void
    {
        $fresh = static::find($this->id);
        // Only auto-complete running batches (not paused, cancelled, etc.)
        if (!$fresh || $fresh->status !== 'running') {
            return;
        }
        $done = $fresh->success_count + $fresh->error_count + $fresh->skipped_count;
        if ($done >= $fresh->total_items) {
            static::where('id', $this->id)->update([
                'status'       => $fresh->success_count > 0 ? 'completed' : 'failed',
                'completed_at' => now(),
            ]);
        }
    }
}
