<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gsc_daily_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gsc_setting_id')->constrained('gsc_settings')->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('ctr', 8, 6)->default(0);
            $table->decimal('position', 8, 2)->default(0);
            $table->timestamps();
            $table->unique(['gsc_setting_id', 'date']);
        });

        Schema::create('gsc_page_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gsc_setting_id')->constrained('gsc_settings')->cascadeOnDelete();
            $table->date('date');
            $table->string('page', 2048);
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('ctr', 8, 6)->default(0);
            $table->decimal('position', 8, 2)->default(0);
            $table->string('entity_type', 50)->nullable();
            $table->string('entity_id', 255)->nullable();
            $table->timestamps();
            $table->index(['gsc_setting_id', 'date']);
            $table->index(['entity_type', 'entity_id']);
        });

        Schema::create('gsc_query_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gsc_setting_id')->constrained('gsc_settings')->cascadeOnDelete();
            $table->date('date');
            $table->string('query', 1000);
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('ctr', 8, 6)->default(0);
            $table->decimal('position', 8, 2)->default(0);
            $table->timestamps();
            $table->index(['gsc_setting_id', 'date']);
        });

        Schema::create('gsc_page_query_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gsc_setting_id')->constrained('gsc_settings')->cascadeOnDelete();
            $table->date('date');
            $table->string('page', 2048);
            $table->string('query', 1000);
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('ctr', 8, 6)->default(0);
            $table->decimal('position', 8, 2)->default(0);
            $table->timestamps();
            $table->index(['gsc_setting_id', 'date']);
        });

        Schema::create('gsc_country_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gsc_setting_id')->constrained('gsc_settings')->cascadeOnDelete();
            $table->date('date');
            $table->string('country', 10);
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('ctr', 8, 6)->default(0);
            $table->decimal('position', 8, 2)->default(0);
            $table->timestamps();
            $table->unique(['gsc_setting_id', 'date', 'country']);
        });

        Schema::create('gsc_device_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gsc_setting_id')->constrained('gsc_settings')->cascadeOnDelete();
            $table->date('date');
            $table->string('device', 50);
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('ctr', 8, 6)->default(0);
            $table->decimal('position', 8, 2)->default(0);
            $table->timestamps();
            $table->unique(['gsc_setting_id', 'date', 'device']);
        });

        Schema::create('gsc_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gsc_setting_id')->constrained('gsc_settings')->cascadeOnDelete();
            $table->string('type', 20)->default('incremental');
            $table->string('status', 20)->default('running');
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->unsignedInteger('rows_imported')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['gsc_setting_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gsc_sync_logs');
        Schema::dropIfExists('gsc_device_stats');
        Schema::dropIfExists('gsc_country_stats');
        Schema::dropIfExists('gsc_page_query_stats');
        Schema::dropIfExists('gsc_query_stats');
        Schema::dropIfExists('gsc_page_stats');
        Schema::dropIfExists('gsc_daily_stats');
    }
};
