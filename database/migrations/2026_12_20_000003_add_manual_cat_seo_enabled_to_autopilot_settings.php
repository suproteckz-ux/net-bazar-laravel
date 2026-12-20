<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Adds the manual_cat_seo_enabled flag so the daily scheduled discovery of
// manual categories can be toggled independently of the primary product pipeline
// (D04/NB-SEO-09).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('autopilot_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('autopilot_settings', 'manual_cat_seo_enabled')) {
                $table->boolean('manual_cat_seo_enabled')->default(false)->after('new_products_enabled');
            }
        });
    }

    public function down(): void
    {
        Schema::table('autopilot_settings', function (Blueprint $table) {
            if (Schema::hasColumn('autopilot_settings', 'manual_cat_seo_enabled')) {
                $table->dropColumn('manual_cat_seo_enabled');
            }
        });
    }
};
