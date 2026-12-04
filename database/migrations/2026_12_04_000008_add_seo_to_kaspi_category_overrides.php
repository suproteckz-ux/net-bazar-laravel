<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('kaspi_category_overrides')) {
            return;
        }
        // seo_title/meta_description/h1/seo_text already exist in the base create migration.
        // Only add the AI tracking columns that are genuinely new.
        Schema::table('kaspi_category_overrides', function (Blueprint $table) {
            if (!Schema::hasColumn('kaspi_category_overrides', 'seo_ai_generated')) {
                $table->boolean('seo_ai_generated')->default(false)->after('seo_text');
            }
            if (!Schema::hasColumn('kaspi_category_overrides', 'seo_status')) {
                $table->string('seo_status', 20)->default('draft')->after('seo_ai_generated');
            }
            // Also add seo_title/etc in case running on a DB built before the base migration added them
            if (!Schema::hasColumn('kaspi_category_overrides', 'seo_title')) {
                $table->string('seo_title', 255)->nullable()->after('display_name');
            }
            if (!Schema::hasColumn('kaspi_category_overrides', 'meta_description')) {
                $table->string('meta_description', 500)->nullable()->after('seo_title');
            }
            if (!Schema::hasColumn('kaspi_category_overrides', 'h1')) {
                $table->string('h1', 255)->nullable()->after('meta_description');
            }
            if (!Schema::hasColumn('kaspi_category_overrides', 'seo_text')) {
                $table->text('seo_text')->nullable()->after('h1');
            }
        });
    }

    public function down(): void
    {
        Schema::table('kaspi_category_overrides', function (Blueprint $table) {
            foreach (['seo_ai_generated', 'seo_status'] as $col) {
                if (Schema::hasColumn('kaspi_category_overrides', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
