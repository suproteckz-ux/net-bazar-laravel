<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductSeoOverride extends Model
{
    protected $table      = 'product_seo_overrides';
    protected $primaryKey = 'sku';
    protected $keyType    = 'string';
    public    $incrementing = false;

    protected $fillable = [
        'sku',
        'seo_title',
        'meta_description',
        'h1',
        'draft_editorial_description',
        'status',
        'applied_by',
        'applied_version',
        'ai_generated',
        'ai_model',
        'generated_at',
        'approved_by',
        'approved_at',
        'ai_warnings',
        'ai_missing_info',
        'has_blocking_warnings',
    ];

    protected $casts = [
        'ai_generated'          => 'boolean',
        'has_blocking_warnings' => 'boolean',
        'ai_warnings'           => 'array',
        'ai_missing_info'       => 'array',
        'generated_at'          => 'datetime',
        'approved_at'           => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'sku', 'sku');
    }

    public function revisions(): HasMany
    {
        // SeoRevision stores the product SKU in entity_id, not in a 'sku' column
        return $this->hasMany(SeoRevision::class, 'entity_id', 'sku');
    }

    // Returns true when this override provides all three core SEO fields
    public function isComplete(): bool
    {
        return !empty($this->seo_title)
            && !empty($this->meta_description)
            && !empty($this->h1);
    }

    // Returns true when at least one field is filled
    public function isPartial(): bool
    {
        return !empty($this->seo_title)
            || !empty($this->meta_description)
            || !empty($this->h1);
    }
}
