<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('primary_seo_discovery_runs', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20)->default('catalog');     // catalog|new_products
            $table->string('status', 20)->default('running');   // running|completed|failed
            $table->unsignedInteger('found')->default(0);
            $table->unsignedInteger('dispatched')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->text('error_message')->nullable();
            $table->json('metadata')->nullable();               // daily_limit, batch_size, filters applied
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sitemap_submission_logs', function (Blueprint $table) {
            $table->id();
            $table->string('sitemap_url', 500);
            $table->string('status', 20)->default('pending');   // pending|submitted|failed
            $table->unsignedSmallInteger('http_code')->nullable();
            $table->text('response_message')->nullable();
            $table->boolean('is_auto')->default(false);         // true = scheduled, false = manual
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sitemap_submission_logs');
        Schema::dropIfExists('primary_seo_discovery_runs');
    }
};
