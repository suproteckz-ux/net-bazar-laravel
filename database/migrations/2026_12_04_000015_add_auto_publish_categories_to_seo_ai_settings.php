<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Separate toggle for category auto-publish — deliberately independent from
// the product auto-publish flag so owners can enable them on separate schedules.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_ai_settings')) {
            return;
        }
        if (!Schema::hasColumn('seo_ai_settings', 'auto_publish_categories_on_success')) {
            Schema::table('seo_ai_settings', function (Blueprint $table) {
                $table->boolean('auto_publish_categories_on_success')->default(false)->after('auto_publish_on_success');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('seo_ai_settings', 'auto_publish_categories_on_success')) {
            Schema::table('seo_ai_settings', function (Blueprint $table) {
                $table->dropColumn('auto_publish_categories_on_success');
            });
        }
    }
};
