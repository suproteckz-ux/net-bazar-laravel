<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Changes the default value of product_seo_overrides.status from 'published' to 'draft'
// so new SEO entries created via the Filament form are not immediately live.
return new class extends Migration
{
    public function up(): void
    {
        // SQLite (used in tests) does not support MODIFY COLUMN; skip gracefully
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        if (Schema::hasColumn('product_seo_overrides', 'status')) {
            DB::statement(
                "ALTER TABLE product_seo_overrides MODIFY COLUMN status ENUM('draft','pending_approval','published','auto') NOT NULL DEFAULT 'draft'"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        if (Schema::hasColumn('product_seo_overrides', 'status')) {
            DB::statement(
                "ALTER TABLE product_seo_overrides MODIFY COLUMN status ENUM('draft','pending_approval','published','auto') NOT NULL DEFAULT 'published'"
            );
        }
    }
};
