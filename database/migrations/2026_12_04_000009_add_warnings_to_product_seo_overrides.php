<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Stores AI warnings and missing_information from each generation run.
// has_blocking_warnings enables safe mass-publication: records with critical
// contradictions are excluded from bulk Approve / Publish actions.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('product_seo_overrides')) {
            return;
        }
        Schema::table('product_seo_overrides', function (Blueprint $table) {
            if (!Schema::hasColumn('product_seo_overrides', 'ai_warnings')) {
                $table->text('ai_warnings')->nullable()->after('draft_editorial_description');
            }
            if (!Schema::hasColumn('product_seo_overrides', 'ai_missing_info')) {
                $table->text('ai_missing_info')->nullable()->after('ai_warnings');
            }
            if (!Schema::hasColumn('product_seo_overrides', 'has_blocking_warnings')) {
                $table->boolean('has_blocking_warnings')->default(false)->after('ai_missing_info');
            }
        });
    }

    public function down(): void
    {
        Schema::table('product_seo_overrides', function (Blueprint $table) {
            foreach (['ai_warnings', 'ai_missing_info', 'has_blocking_warnings'] as $col) {
                if (Schema::hasColumn('product_seo_overrides', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
