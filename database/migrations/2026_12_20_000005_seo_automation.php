<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('autopilot_settings', function (Blueprint $t) {
            $t->boolean('kaspi_cat_seo_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('autopilot_settings', fn (Blueprint $t) => $t->dropColumn('kaspi_cat_seo_enabled'));
    }
};
