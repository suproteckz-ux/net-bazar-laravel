<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('technical_seo_audits', function (Blueprint $table) {
            $table->id();
            $table->string('status', 20)->default('running');       // running|completed|failed
            $table->boolean('is_auto')->default(false);
            $table->json('results')->nullable();                    // structured audit findings
            $table->json('summary')->nullable();                    // pass/warn/fail counts per check
            $table->unsignedInteger('checks_passed')->default(0);
            $table->unsignedInteger('checks_warned')->default(0);
            $table->unsignedInteger('checks_failed')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('technical_seo_audits');
    }
};
