<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prepares gsc_page_query_stats for ON CONFLICT upserts:
 *   - Reduces page and query column lengths to fit MySQL utf8mb4 index key size limits.
 *     (BIGINT 8 + DATE 3 + VARCHAR(500)×4×2 = 4011 > 3072, so use 400+200 = 2411 OK)
 *   - Adds a unique index on (gsc_setting_id, date, page, query).
 *
 * This table was created in migration 000017 but was never populated because
 * GscSyncService did not include a syncPageQueries() call. The unique constraint
 * is added now alongside the new sync method.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE gsc_page_query_stats MODIFY page  VARCHAR(400) NOT NULL');
            DB::statement('ALTER TABLE gsc_page_query_stats MODIFY query VARCHAR(200) NOT NULL');
        }

        Schema::table('gsc_page_query_stats', function (Blueprint $table) {
            $table->unique(['gsc_setting_id', 'date', 'page', 'query'], 'gsc_pq_stats_uniq');
        });
    }

    public function down(): void
    {
        Schema::table('gsc_page_query_stats', function (Blueprint $table) {
            $table->dropUnique('gsc_pq_stats_uniq');
        });
    }
};
