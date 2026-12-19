<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_categories', function (Blueprint $table) {
            $table->string('supplier_code', 10);
            $table->string('external_category_id', 80);
            $table->primary(['supplier_code', 'external_category_id']);
            $table->foreignId('manual_category_id')->unique()->constrained('manual_categories')->restrictOnDelete();
            $table->string('source_name');
            $table->unsignedBigInteger('revision');
            $table->boolean('indexable')->default(false);
        });
        Schema::create('supplier_products', function (Blueprint $table) {
            $table->string('supplier_code', 10);
            $table->string('external_product_id', 80);
            $table->primary(['supplier_code', 'external_product_id']);
            $table->string('sku')->unique();
            $table->foreign('sku')->references('sku')->on('products')->restrictOnDelete();
            $table->string('article');
            $table->string('normalized_article')->index();
            $table->longText('description');
            $table->json('attributes');
            $table->json('media');
            $table->unsignedSmallInteger('delivery_min_days')->nullable();
            $table->unsignedSmallInteger('delivery_max_days')->nullable();
            $table->string('observed_at', 40);
            $table->boolean('indexable')->default(false);
            $table->unsignedBigInteger('revision');
        });
        Schema::create('supplier_media', function (Blueprint $table) {
            $table->char('sha256', 64)->primary();
            $table->string('mime', 40);
            $table->longText('encoded');
        });
        Schema::create('supplier_product_media', function (Blueprint $table) {
            $table->string('sku');
            $table->char('sha256', 64);
            $table->primary(['sku', 'sha256']);
            $table->foreign('sku')->references('sku')->on('supplier_products')->cascadeOnDelete();
            $table->foreign('sha256')->references('sha256')->on('supplier_media');
        });
        Schema::create('supplier_operations', function (Blueprint $table) {
            $table->string('supplier_code', 10);
            $table->uuid('operation_id');
            $table->primary(['supplier_code', 'operation_id']);
            $table->string('action', 20);
            $table->char('digest', 64);
            $table->json('result')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        if (DB::table('supplier_products')->exists() || DB::table('supplier_categories')->exists()) {
            throw new RuntimeException('Restore the supplier snapshot before removing identity maps.');
        }
        Schema::dropIfExists('supplier_operations');
        Schema::dropIfExists('supplier_product_media');
        Schema::dropIfExists('supplier_media');
        Schema::dropIfExists('supplier_products');
        Schema::dropIfExists('supplier_categories');
    }
};
