<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SitemapSubmissionLog extends Model
{
    protected $table = 'sitemap_submission_logs';

    protected $fillable = [
        'sitemap_url',
        'status',
        'http_code',
        'response_message',
        'is_auto',
        'submitted_at',
    ];

    protected $casts = [
        'is_auto'      => 'boolean',
        'submitted_at' => 'datetime',
    ];
}
