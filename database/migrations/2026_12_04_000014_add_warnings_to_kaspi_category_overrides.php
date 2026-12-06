<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// AI warning columns for category SEO — mirrors product_seo_overrides.ai_warnings pattern.
// Needed by GenerateCategorySeoJob to persist warnings from OpenAI response.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('kaspi_category_overrides')) {
            return;
        }
        Schema::table('kaspi_category_overrides', function (Blueprint $table) {
            if (!Schema::hasColumn('kaspi_category_overrides', 'ai_warnings')) {
                $table->json('ai_warnings')->nullable()->after('draft_seo_text');
            }
            if (!Schema::hasColumn('kaspi_category_overrides', 'ai_missing_info')) {
                $table->json('ai_missing_info')->nullable()->after('ai_warnings');
            }
            if (!Schema::hasColumn('kaspi_category_overrides', 'has_blocking_warnings')) {
                $table->boolean('has_blocking_warnings')->default(false)->after('ai_missing_info');
            }
        });
    }

    public function down(): void
    {
        Schema::table('kaspi_category_overrides', function (Blueprint $table) {
            foreach (['ai_warnings', 'ai_missing_info', 'has_blocking_warnings'] as $col) {
                if (Schema::hasColumn('kaspi_category_overrides', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
