<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds unique constraints required for ON CONFLICT upserts in gsc_page_stats
 * and gsc_query_stats. These were missing from migration 000017.
 *
 * Also reduces page/query column lengths for MySQL utf8mb4 index key size limits
 * (InnoDB cap: 3072 bytes; BIGINT+DATE+VARCHAR(700)×4 = 2811 bytes ≤ limit).
 */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL only: reduce column lengths before adding unique indexes.
        // SQLite has no index key size limit, so this step is skipped there.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE gsc_page_stats  MODIFY page  VARCHAR(700) NOT NULL');
            DB::statement('ALTER TABLE gsc_query_stats MODIFY query VARCHAR(700) NOT NULL');
        }

        Schema::table('gsc_page_stats', function (Blueprint $table) {
            $table->unique(['gsc_setting_id', 'date', 'page'], 'gsc_page_stats_uniq');
        });

        Schema::table('gsc_query_stats', function (Blueprint $table) {
            $table->unique(['gsc_setting_id', 'date', 'query'], 'gsc_query_stats_uniq');
        });
    }

    public function down(): void
    {
        Schema::table('gsc_query_stats', function (Blueprint $table) {
            $table->dropUnique('gsc_query_stats_uniq');
        });

        Schema::table('gsc_page_stats', function (Blueprint $table) {
            $table->dropUnique('gsc_page_stats_uniq');
        });
    }
};
