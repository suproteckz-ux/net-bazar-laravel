<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Adds the same AI draft/publish workflow to manual_categories that kaspi_category_overrides
// already has: draft columns (kept separate from live fields until owner publishes),
// workflow status, AI-generated flag, and warning columns.
//
// Field mapping vs kaspi_category_overrides:
//   draft_meta_description → publishes to manual_categories.seo_description
//   draft_seo_text         → publishes to manual_categories.description
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manual_categories', function (Blueprint $table) {
            if (!Schema::hasColumn('manual_categories', 'draft_seo_title')) {
                $table->string('draft_seo_title', 255)->nullable()->after('seo_description');
            }
            if (!Schema::hasColumn('manual_categories', 'draft_meta_description')) {
                $table->string('draft_meta_description', 500)->nullable()->after('draft_seo_title');
            }
            if (!Schema::hasColumn('manual_categories', 'draft_h1')) {
                $table->string('draft_h1', 255)->nullable()->after('draft_meta_description');
            }
            if (!Schema::hasColumn('manual_categories', 'draft_seo_text')) {
                $table->text('draft_seo_text')->nullable()->after('draft_h1');
            }
            if (!Schema::hasColumn('manual_categories', 'seo_ai_generated')) {
                $table->boolean('seo_ai_generated')->default(false)->after('draft_seo_text');
            }
            if (!Schema::hasColumn('manual_categories', 'seo_status')) {
                $table->string('seo_status', 20)->default('none')->after('seo_ai_generated');
            }
            if (!Schema::hasColumn('manual_categories', 'ai_warnings')) {
                $table->json('ai_warnings')->nullable()->after('seo_status');
            }
            if (!Schema::hasColumn('manual_categories', 'ai_missing_info')) {
                $table->json('ai_missing_info')->nullable()->after('ai_warnings');
            }
            if (!Schema::hasColumn('manual_categories', 'has_blocking_warnings')) {
                $table->boolean('has_blocking_warnings')->default(false)->after('ai_missing_info');
            }
        });
    }

    public function down(): void
    {
        Schema::table('manual_categories', function (Blueprint $table) {
            $cols = [
                'draft_seo_title', 'draft_meta_description', 'draft_h1', 'draft_seo_text',
                'seo_ai_generated', 'seo_status', 'ai_warnings', 'ai_missing_info', 'has_blocking_warnings',
            ];
            foreach ($cols as $col) {
                if (Schema::hasColumn('manual_categories', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
