<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_generation_batches')) {
            return;
        }
        if (Schema::hasColumn('seo_generation_batches', 'pilot_limit')) {
            return;
        }
        Schema::table('seo_generation_batches', function (Blueprint $table) {
            // When set, batch auto-pauses after this many successes (control-sample mode).
            // NULL = no limit (process all items). Set via UI before starting the scheduler.
            $table->unsignedInteger('pilot_limit')->nullable()->after('total_items');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('seo_generation_batches', 'pilot_limit')) {
            Schema::table('seo_generation_batches', function (Blueprint $table) {
                $table->dropColumn('pilot_limit');
            });
        }
    }
};
