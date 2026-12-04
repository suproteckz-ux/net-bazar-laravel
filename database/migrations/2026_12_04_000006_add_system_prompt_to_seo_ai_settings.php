<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_ai_settings')) {
            return;
        }
        if (Schema::hasColumn('seo_ai_settings', 'system_prompt_product')) {
            return;
        }
        Schema::table('seo_ai_settings', function (Blueprint $table) {
            $table->text('system_prompt_product')->nullable()->after('batch_size');
            $table->text('system_prompt_category')->nullable()->after('system_prompt_product');
        });
    }

    public function down(): void
    {
        Schema::table('seo_ai_settings', function (Blueprint $table) {
            $table->dropColumn(['system_prompt_product', 'system_prompt_category']);
        });
    }
};
