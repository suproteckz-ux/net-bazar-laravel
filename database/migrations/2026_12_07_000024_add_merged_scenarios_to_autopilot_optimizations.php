<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('autopilot_optimizations', function (Blueprint $table) {
            // All scenario(s) that triggered this optimization (array of {scenario, opportunity_id, priority_score, priority_reason})
            $table->json('merged_scenarios')->nullable()->after('scenario');
        });
    }

    public function down(): void
    {
        Schema::table('autopilot_optimizations', function (Blueprint $table) {
            $table->dropColumn('merged_scenarios');
        });
    }
};
