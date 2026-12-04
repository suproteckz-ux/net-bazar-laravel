<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Draft columns for page SEO — same isolation pattern as category overrides.
// Live fields (seo_title, meta_description, h1, intro_text) are only updated
// when the owner explicitly publishes the AI-generated draft.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_page_settings')) {
            return;
        }
        Schema::table('seo_page_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('seo_page_settings', 'draft_seo_title')) {
                $table->string('draft_seo_title', 255)->nullable()->after('intro_text');
            }
            if (!Schema::hasColumn('seo_page_settings', 'draft_meta_description')) {
                $table->string('draft_meta_description', 500)->nullable()->after('draft_seo_title');
            }
            if (!Schema::hasColumn('seo_page_settings', 'draft_h1')) {
                $table->string('draft_h1', 255)->nullable()->after('draft_meta_description');
            }
            if (!Schema::hasColumn('seo_page_settings', 'draft_intro_text')) {
                $table->text('draft_intro_text')->nullable()->after('draft_h1');
            }
        });
    }

    public function down(): void
    {
        Schema::table('seo_page_settings', function (Blueprint $table) {
            foreach (['draft_seo_title', 'draft_meta_description', 'draft_h1', 'draft_intro_text'] as $col) {
                if (Schema::hasColumn('seo_page_settings', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
