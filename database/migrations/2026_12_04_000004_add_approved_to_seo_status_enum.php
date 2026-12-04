<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Adds 'approved' to the product_seo_overrides.status enum without touching existing data.
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        if (Schema::hasColumn('product_seo_overrides', 'status')) {
            DB::statement(
                "ALTER TABLE product_seo_overrides MODIFY COLUMN status ENUM('draft','pending_approval','approved','published','auto') NOT NULL DEFAULT 'draft'"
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
                "ALTER TABLE product_seo_overrides MODIFY COLUMN status ENUM('draft','pending_approval','published','auto') NOT NULL DEFAULT 'draft'"
            );
        }
    }
};
