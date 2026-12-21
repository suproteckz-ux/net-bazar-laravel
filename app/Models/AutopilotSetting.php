<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutopilotSetting extends Model
{
    protected $table = 'autopilot_settings';

    protected $fillable = [
        'is_enabled',
        'run_time',
        'analysis_period_days',
        'extended_period_days',
        'min_impressions_low_ctr',
        'min_impressions_position',
        'ctr_low_threshold',
        'position_growth_min',
        'position_growth_max',
        'decline_check_weeks',
        'max_pages_per_day',
        'min_days_between_changes',
        'protect_successful_pages',
        'optimize_products',
        'optimize_categories',
        'auto_publish',
        // Primary SEO pipeline
        'primary_seo_enabled',
        'daily_primary_limit',
        'primary_seo_auto_publish',
        'new_products_enabled',
        'manual_cat_seo_enabled',
        'audit_extended','audit_batch','audit_rpm',
        'kaspi_cat_seo_enabled',
        'batch_size',
        // Sitemap scheduling
        'sitemap_update_time',
        'sitemap_submit_day',
        'sitemap_submit_time',
        'sitemap_auto_submit',
        // Technical audit scheduling
        'tech_audit_time',
        // AI
        'ai_model',
        'ai_model_quality',
        'ai_quality_model_enabled',
        'ai_max_tokens',
        'ai_timeout_seconds',
        'ai_retries',
        'daily_budget_usd',
        'monthly_budget_usd',
        'max_cost_per_optimization',
        'weekly_report_enabled',
        'weekly_report_day',
        'weekly_report_time',
        'system_prompt_autopilot',
        'excluded_entity_keys',
        'baseline_date',
        'baseline_stats',
    ];

    protected $casts = [
        'is_enabled'                => 'boolean',
        'ctr_low_threshold'         => 'float',
        'position_growth_min'       => 'float',
        'position_growth_max'       => 'float',
        'protect_successful_pages'  => 'boolean',
        'optimize_products'         => 'boolean',
        'optimize_categories'       => 'boolean',
        'auto_publish'              => 'boolean',
        'primary_seo_enabled'       => 'boolean',
        'primary_seo_auto_publish'  => 'boolean',
        'new_products_enabled'      => 'boolean',
        'manual_cat_seo_enabled'    => 'boolean',
        'kaspi_cat_seo_enabled'    => 'boolean',
        'sitemap_auto_submit'       => 'boolean',
        'ai_quality_model_enabled'  => 'boolean',
        'daily_budget_usd'          => 'decimal:4',
        'monthly_budget_usd'        => 'decimal:4',
        'max_cost_per_optimization' => 'decimal:4',
        'weekly_report_enabled'     => 'boolean',
        'excluded_entity_keys'      => 'array',
        'baseline_date'             => 'date',
        'baseline_stats'            => 'array',
    ];

    public static function current(): self
    {
        return static::firstOrCreate(['id' => 1], [
            'is_enabled'                => false,
            'run_time'                  => '03:00',
            'analysis_period_days'      => 28,
            'extended_period_days'      => 90,
            'min_impressions_low_ctr'   => 100,
            'min_impressions_position'  => 50,
            'ctr_low_threshold'         => 0.0200,
            'position_growth_min'       => 4.00,
            'position_growth_max'       => 20.00,
            'decline_check_weeks'       => 3,
            'max_pages_per_day'         => 50,
            'min_days_between_changes'  => 28,
            'protect_successful_pages'  => true,
            'optimize_products'         => true,
            'optimize_categories'       => true,
            'auto_publish'              => true,
            // Primary SEO pipeline defaults
            'primary_seo_enabled'       => false,
            'daily_primary_limit'       => 500,
            'primary_seo_auto_publish'  => true,
            'new_products_enabled'      => false,
            'manual_cat_seo_enabled'    => false,
            'kaspi_cat_seo_enabled'    => false,
            'batch_size'                => 50,
            // Sitemap scheduling defaults
            'sitemap_update_time'       => '01:00',
            'sitemap_submit_day'        => 'monday',
            'sitemap_submit_time'       => '01:30',
            'sitemap_auto_submit'       => false,
            // Technical audit default
            'tech_audit_time'           => '04:00',
            // AI
            'ai_max_tokens'             => 1200,
            'ai_timeout_seconds'        => 45,
            'ai_retries'                => 2,
            'max_cost_per_optimization' => 0.0500,
            'weekly_report_enabled'     => true,
            'weekly_report_day'         => 'sunday',
            'weekly_report_time'        => '03:00',
        ]);
    }

    public static function isEnabled(): bool
    {
        try {
            return (bool) static::where('id', 1)->value('is_enabled');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Effective primary model — falls back to SeoAiSetting.model if not set. */
    public function resolvedModel(): string
    {
        if (!empty($this->ai_model)) {
            return $this->ai_model;
        }
        try {
            return SeoAiSetting::current()->model;
        } catch (\Throwable) {
            return 'gpt-4o-mini';
        }
    }

    /** Effective quality model (when quality tier is enabled). */
    public function resolvedQualityModel(): ?string
    {
        if (!$this->ai_quality_model_enabled) {
            return null;
        }
        return $this->ai_model_quality ?: null;
    }

    /** Check if a given entity key (e.g. "product:SKU123") is explicitly excluded. */
    public function isExcluded(string $entityType, string $entityId): bool
    {
        $key = "{$entityType}:{$entityId}";
        $excluded = $this->excluded_entity_keys ?? [];
        return in_array($key, $excluded, true);
    }
}
