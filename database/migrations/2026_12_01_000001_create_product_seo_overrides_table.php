<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCC integration layer: stores approved SEO field overrides from SEO Control Center.
// Written by SCC's staging adapter; read by ProductController and CatalogController.
// Never overwritten by imports — editorial override wins over Kaspi data.
return new class extends Migration
{
    public function up(): void
    {
        // Guard: if SCC already created this table on production, skip silently.
        if (Schema::hasTable('product_seo_overrides')) {
            return;
        }

        Schema::create('product_seo_overrides', function (Blueprint $table) {
            $table->string('sku')->primary();
            $table->string('seo_title', 255)->nullable();
            $table->string('meta_description', 500)->nullable();
            $table->string('h1', 255)->nullable();
            $table->string('applied_by', 64)->nullable();   // SCC change_id
            $table->string('applied_version', 64)->nullable(); // SCC observed_version
            $table->timestamps();

            $table->foreign('sku')->references('sku')->on('products')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_seo_overrides');
    }
};
