<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KaspiCategoryOverride extends Model
{
    protected $table        = 'kaspi_category_overrides';
    protected $primaryKey   = 'category_id';
    public    $incrementing = false;
    protected $keyType      = 'string';

    protected $fillable = [
        'category_id',
        'display_name',
        'display_order',
        'seo_title',
        'meta_description',
        'h1',
        'seo_text',
        'custom_image',
        'seo_ai_generated',
        'seo_status',
        'draft_seo_title',
        'draft_meta_description',
        'draft_h1',
        'draft_seo_text',
        'ai_warnings',
        'ai_missing_info',
        'has_blocking_warnings',
    ];

    protected $casts = [
        'ai_warnings'           => 'array',
        'ai_missing_info'       => 'array',
        'has_blocking_warnings' => 'boolean',
        'seo_ai_generated'      => 'boolean',
    ];

    public function hasDraft(): bool
    {
        return !empty($this->draft_seo_title);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(KaspiCategory::class, 'category_id');
    }
}
