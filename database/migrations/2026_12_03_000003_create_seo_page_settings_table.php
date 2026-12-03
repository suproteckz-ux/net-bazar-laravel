<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Stores SEO overrides for static/commercial pages (home, catalog, about, delivery, contacts).
// Keyed by a short page_key string; avoids touching Blade files for each text change.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_page_settings', function (Blueprint $table) {
            $table->string('page_key', 100)->primary(); // 'home', 'catalog', 'about', 'contacts', 'delivery'
            $table->string('seo_title', 255)->nullable();
            $table->string('meta_description', 500)->nullable();
            $table->string('h1', 255)->nullable();
            $table->text('intro_text')->nullable();
            $table->timestamps();
        });

        // Seed default keys so the admin panel always shows the pages
        DB::table('seo_page_settings')->insert([
            ['page_key' => 'home',      'created_at' => now(), 'updated_at' => now()],
            ['page_key' => 'catalog',   'created_at' => now(), 'updated_at' => now()],
            ['page_key' => 'about',     'created_at' => now(), 'updated_at' => now()],
            ['page_key' => 'contacts',  'created_at' => now(), 'updated_at' => now()],
            ['page_key' => 'delivery',  'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_page_settings');
    }
};
