<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('autopilot_reports', function (Blueprint $table) {
            $table->timestamp('file_deleted_at')->nullable()->after('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('autopilot_reports', function (Blueprint $table) {
            $table->dropColumn('file_deleted_at');
        });
    }
};
