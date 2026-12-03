<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Extends the initial product_seo_overrides table with workflow and AI tracking fields.
// The initial table was designed for SCC writes only; these fields enable the native Filament SEO admin.
return new class extends Migration
{
    public function up(): void
    {
        // Guard each column individually — table may have been created by SCC with some columns already present.
        Schema::table('product_seo_overrides', function (Blueprint $table) {
            if (!Schema::hasColumn('product_seo_overrides', 'status')) {
                $table->enum('status', ['draft', 'pending_approval', 'published', 'auto'])
                      ->default('published')
                      ->after('h1');
            }
            if (!Schema::hasColumn('product_seo_overrides', 'ai_generated')) {
                $table->boolean('ai_generated')->default(false)->after('status');
            }
            if (!Schema::hasColumn('product_seo_overrides', 'ai_model')) {
                $table->string('ai_model', 100)->nullable()->after('ai_generated');
            }
            if (!Schema::hasColumn('product_seo_overrides', 'generated_at')) {
                $table->timestamp('generated_at')->nullable()->after('ai_model');
            }
            if (!Schema::hasColumn('product_seo_overrides', 'approved_by')) {
                $table->string('approved_by', 100)->nullable()->after('generated_at');
            }
            if (!Schema::hasColumn('product_seo_overrides', 'approved_at')) {
                $table->timestamp('approved_at')->nullable()->after('approved_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('product_seo_overrides', function (Blueprint $table) {
            $table->dropColumn(['status', 'ai_generated', 'ai_model', 'generated_at', 'approved_by', 'approved_at']);
        });
    }
};
