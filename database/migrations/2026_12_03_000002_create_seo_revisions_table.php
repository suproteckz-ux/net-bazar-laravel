<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_revisions', function (Blueprint $table) {
            $table->id();
            $table->string('entity_type', 50); // 'product', 'kaspi_category', 'manual_category', 'page'
            $table->string('entity_id', 255);  // sku, category_id, page_key
            $table->string('field', 100);      // seo_title, meta_description, h1
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->string('changed_by', 100)->nullable();
            $table->string('source', 50)->default('manual'); // manual, ai, import, system
            $table->string('ai_model', 100)->nullable();
            $table->string('status', 50)->nullable();        // snapshot of entity status at time of change
            $table->timestamp('created_at')->useCurrent();

            $table->index(['entity_type', 'entity_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_revisions');
    }
};
