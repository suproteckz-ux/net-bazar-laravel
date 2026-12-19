<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('autopilot_settings', function (Blueprint $table) {
            // Primary SEO pipeline (§5.1) — existing catalog without SEO
            $table->boolean('primary_seo_enabled')->default(false)->after('auto_publish');
            $table->unsignedInteger('daily_primary_limit')->default(500)->after('primary_seo_enabled');
            $table->boolean('primary_seo_auto_publish')->default(true)->after('daily_primary_limit');

            // New product detection (§5.2) — auto-enqueue after import
            $table->boolean('new_products_enabled')->default(false)->after('primary_seo_auto_publish');

            // Batch size for chunked processing
            $table->unsignedInteger('batch_size')->default(50)->after('new_products_enabled');

            // Sitemap scheduling
            $table->string('sitemap_update_time', 5)->default('01:00')->after('batch_size');
            $table->string('sitemap_submit_day', 10)->default('monday')->after('sitemap_update_time');
            $table->string('sitemap_submit_time', 5)->default('01:30')->after('sitemap_submit_day');
            $table->boolean('sitemap_auto_submit')->default(false)->after('sitemap_submit_time');

            // Technical SEO audit scheduling
            $table->string('tech_audit_time', 5)->default('04:00')->after('sitemap_auto_submit');

            // GSC-autopilot max daily limit (renamed semantics: was 5, now explicit)
            // Existing max_pages_per_day column kept — alter default via seed/update
        });

        // Raise the default to 50 for new installs; existing rows keep their value until updated via UI
        DB::table('autopilot_settings')->where('id', 1)->where('max_pages_per_day', 5)->update(['max_pages_per_day' => 50]);
    }

    public function down(): void
    {
        Schema::table('autopilot_settings', function (Blueprint $table) {
            $table->dropColumn([
                'primary_seo_enabled',
                'daily_primary_limit',
                'primary_seo_auto_publish',
                'new_products_enabled',
                'batch_size',
                'sitemap_update_time',
                'sitemap_submit_day',
                'sitemap_submit_time',
                'sitemap_auto_submit',
                'tech_audit_time',
            ]);
        });
    }
};
