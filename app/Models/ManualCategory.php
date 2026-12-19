<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ManualCategory extends Model
{
    protected $fillable = [
        'name', 'slug', 'parent_id', 'kaspi_parent_id', 'h1', 'description',
        'seo_title', 'seo_description', 'image_path', 'sort_order', 'is_active',
        // AI SEO workflow (added in migration 000029)
        'draft_seo_title', 'draft_meta_description', 'draft_h1', 'draft_seo_text',
        'seo_ai_generated', 'seo_status',
        'ai_warnings', 'ai_missing_info', 'has_blocking_warnings',
    ];

    protected $casts = [
        'is_active'             => 'boolean',
        'sort_order'            => 'integer',
        'seo_ai_generated'      => 'boolean',
        'has_blocking_warnings' => 'boolean',
        'ai_warnings'           => 'array',
        'ai_missing_info'       => 'array',
    ];

    public function hasDraft(): bool
    {
        return !empty($this->draft_seo_title);
    }

    public function isFullySeoPublished(): bool
    {
        return $this->seo_status === 'published'
            && !empty($this->seo_title)
            && !empty($this->seo_description)
            && !empty($this->h1);
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(
            Product::class,
            'product_manual_categories',
            'manual_category_id',
            'sku'
        )->withPivot('sort_order');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(ManualCategory::class, 'parent_id');
    }

    public function kaspiParent(): BelongsTo
    {
        return $this->belongsTo(KaspiCategory::class, 'kaspi_parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(ManualCategory::class, 'parent_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
