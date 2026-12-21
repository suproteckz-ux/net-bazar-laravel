<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('autopilot_settings', function (Blueprint $t) {
            $t->boolean('audit_extended')->default(false);
            $t->unsignedSmallInteger('audit_batch')->default(5);
            $t->unsignedSmallInteger('audit_rpm')->default(20);
        });
        Schema::create('seo_crawls', function (Blueprint $t) {
            $t->id();
            $t->boolean('full');
            $t->string('state', 24);
            $t->unsignedInteger('total')->default(0);
            $t->timestamps();
        });
        Schema::create('seo_checks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('crawl_id')->index();
            $t->text('url');
            $t->string('digest', 64);
            $t->unique(['crawl_id', 'digest']);
            $t->string('kind', 24);
            $t->string('state', 24)->index();
            $t->json('issues')->nullable();
            $t->json('facts')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['seo_checks', 'seo_crawls'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('autopilot_settings', fn (Blueprint $t) => $t->dropColumn(['audit_extended', 'audit_batch', 'audit_rpm']));
    }
};
