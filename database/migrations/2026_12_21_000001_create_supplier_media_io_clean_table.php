<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_media_io_clean', function (Blueprint $table) {
            $table->string('original_sha256', 64)->primary();
            $table->string('output_sha256', 64)->unique();
            $table->float('score', 8, 4);
            $table->float('residual', 8, 4);
            $table->timestamp('published_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_media_io_clean');
    }
};
