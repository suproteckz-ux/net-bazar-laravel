<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seo_generation_batches', function (Blueprint $table) {
            // 'manual_category_pipeline' is 24 chars; original varchar(20) caused
            // SQLSTATE[22001] truncation errors, silently failing all manual-category
            // SEO generation (BUG-01 / NB-SEO-08).
            $table->string('type', 50)->default('product')->change();
        });
    }

    public function down(): void
    {
        Schema::table('seo_generation_batches', function (Blueprint $table) {
            $table->string('type', 20)->default('product')->change();
        });
    }
};
