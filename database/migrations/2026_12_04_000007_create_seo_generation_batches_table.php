<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('seo_generation_batches')) {
            return;
        }
        Schema::create('seo_generation_batches', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20)->default('product');   // product | category | page
            $table->string('status', 20)->default('pending'); // pending | running | completed | failed | cancelled
            $table->integer('total_items')->default(0);
            $table->integer('success_count')->default(0);
            $table->integer('error_count')->default(0);
            $table->integer('skipped_count')->default(0);
            $table->decimal('estimated_cost_usd', 10, 4)->default(0);
            $table->decimal('actual_cost_usd', 10, 4)->default(0);
            $table->string('filter_description', 500)->nullable();  // human-readable scope label
            $table->string('started_by', 255)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_generation_batches');
    }
};
