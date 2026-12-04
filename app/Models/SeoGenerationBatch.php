<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoGenerationBatch extends Model
{
    protected $table = 'seo_generation_batches';

    protected $fillable = [
        'type', 'status',
        'total_items', 'success_count', 'error_count', 'skipped_count',
        'estimated_cost_usd', 'actual_cost_usd',
        'filter_description', 'started_by',
        'started_at', 'completed_at',
    ];

    protected $casts = [
        'started_at'          => 'datetime',
        'completed_at'        => 'datetime',
        'estimated_cost_usd'  => 'decimal:4',
        'actual_cost_usd'     => 'decimal:4',
    ];

    public function incrementSuccess(): void
    {
        static::where('id', $this->id)->increment('success_count');
        $this->checkCompletion();
    }

    public function incrementError(): void
    {
        static::where('id', $this->id)->increment('error_count');
        $this->checkCompletion();
    }

    public function incrementSkipped(): void
    {
        static::where('id', $this->id)->increment('skipped_count');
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
            'completed' => 'Завершено',
            'failed'    => 'Ошибка',
            'cancelled' => 'Отменено',
            default     => $this->status,
        };
    }

    private function checkCompletion(): void
    {
        $fresh = static::find($this->id);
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
