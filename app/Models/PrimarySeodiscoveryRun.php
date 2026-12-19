<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PrimarySeodiscoveryRun extends Model
{
    protected $table = 'primary_seo_discovery_runs';

    protected $fillable = [
        'type',
        'status',
        'found',
        'dispatched',
        'skipped',
        'error_message',
        'metadata',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'metadata'     => 'array',
        'started_at'   => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function markCompleted(array $data = []): void
    {
        $this->update(array_merge($data, [
            'status'       => 'completed',
            'completed_at' => now(),
        ]));
    }

    public function markFailed(string $message): void
    {
        $this->update([
            'status'        => 'failed',
            'error_message' => mb_substr($message, 0, 500),
            'completed_at'  => now(),
        ]);
    }
}
