<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Draft columns allow AI-generated SEO to be reviewed before going live.
// Live columns (seo_title, meta_description, h1, seo_text) remain untouched
// until the owner explicitly publishes the draft.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('kaspi_category_overrides')) {
            return;
        }
        Schema::table('kaspi_category_overrides', function (Blueprint $table) {
            if (!Schema::hasColumn('kaspi_category_overrides', 'draft_seo_title')) {
                $table->string('draft_seo_title', 255)->nullable()->after('seo_text');
            }
            if (!Schema::hasColumn('kaspi_category_overrides', 'draft_meta_description')) {
                $table->string('draft_meta_description', 500)->nullable()->after('draft_seo_title');
            }
            if (!Schema::hasColumn('kaspi_category_overrides', 'draft_h1')) {
                $table->string('draft_h1', 255)->nullable()->after('draft_meta_description');
            }
            if (!Schema::hasColumn('kaspi_category_overrides', 'draft_seo_text')) {
                $table->text('draft_seo_text')->nullable()->after('draft_h1');
            }
        });
    }

    public function down(): void
    {
        Schema::table('kaspi_category_overrides', function (Blueprint $table) {
            foreach (['draft_seo_title', 'draft_meta_description', 'draft_h1', 'draft_seo_text'] as $col) {
                if (Schema::hasColumn('kaspi_category_overrides', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
