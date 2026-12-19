<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TechnicalSeoAudit extends Model
{
    protected $table = 'technical_seo_audits';

    protected $fillable = [
        'status',
        'is_auto',
        'results',
        'summary',
        'checks_passed',
        'checks_warned',
        'checks_failed',
        'error_message',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'is_auto'       => 'boolean',
        'results'       => 'array',
        'summary'       => 'array',
        'started_at'    => 'datetime',
        'completed_at'  => 'datetime',
    ];

    public static function latest(): ?self
    {
        return static::where('status', 'completed')->orderByDesc('id')->first();
    }

    public function markCompleted(array $data): void
    {
        $this->update(array_merge($data, [
            'status'       => 'completed',
            'completed_at' => now(),
        ]));
    }

    public function markFailed(string $msg): void
    {
        $this->update([
            'status'        => 'failed',
            'error_message' => mb_substr($msg, 0, 500),
            'completed_at'  => now(),
        ]);
    }
}
