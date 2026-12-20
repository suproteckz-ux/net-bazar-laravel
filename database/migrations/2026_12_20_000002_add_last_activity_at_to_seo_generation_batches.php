<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Tracks the last time any job in this batch reported a result.
// Used by the stale-batch detector to avoid falsely failing batches that are
// still making progress but have been running for more than 2 hours (D03/NB-SEO-09).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seo_generation_batches', function (Blueprint $table) {
            if (!Schema::hasColumn('seo_generation_batches', 'last_activity_at')) {
                $table->timestamp('last_activity_at')->nullable()->after('completed_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('seo_generation_batches', function (Blueprint $table) {
            if (Schema::hasColumn('seo_generation_batches', 'last_activity_at')) {
                $table->dropColumn('last_activity_at');
            }
        });
    }
};
