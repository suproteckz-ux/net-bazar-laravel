<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// When auto_publish_on_success = true, the queue worker automatically
// publishes product SEO after successful generation with no blocking warnings.
// Owner enables this after reviewing a control sample.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_ai_settings')) {
            return;
        }
        if (!Schema::hasColumn('seo_ai_settings', 'auto_publish_on_success')) {
            Schema::table('seo_ai_settings', function (Blueprint $table) {
                $table->boolean('auto_publish_on_success')->default(false)->after('system_prompt_category');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('seo_ai_settings', 'auto_publish_on_success')) {
            Schema::table('seo_ai_settings', function (Blueprint $table) {
                $table->dropColumn('auto_publish_on_success');
            });
        }
    }
};
