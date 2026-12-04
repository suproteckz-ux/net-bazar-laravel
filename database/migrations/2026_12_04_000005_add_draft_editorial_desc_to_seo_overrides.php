<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Adds draft_editorial_description to product_seo_overrides.
// Stores the AI-generated editorial description as a draft (workflow-safe).
// Published to products.editorial_description only when SEO is explicitly published.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('product_seo_overrides', 'draft_editorial_description')) {
            Schema::table('product_seo_overrides', function (Blueprint $table) {
                $table->text('draft_editorial_description')->nullable()->after('h1');
            });
        }
    }

    public function down(): void
    {
        Schema::table('product_seo_overrides', function (Blueprint $table) {
            $table->dropColumn('draft_editorial_description');
        });
    }
};
