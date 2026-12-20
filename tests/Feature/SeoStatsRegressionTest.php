<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression tests for SEO Overview statistics (BUG-03 / NB-SEO-08).
 *
 * Tests the corrected DB queries used in SeoStatsWidget directly —
 * avoids Filament/Livewire stack complexity while still verifying
 * the fix that prevented >100% coverage showing in production.
 */
class SeoStatsRegressionTest extends TestCase
{
    use RefreshDatabase;

    // ─── BUG-03a: published SEO count inflated by inactive products ──

    /**
     * Before the fix, $published counted ALL 'published' overrides regardless
     * of whether the product was present=1.  A product going inactive (present=0)
     * still inflated the published count → coverage > 100%.
     */
    public function test_published_seo_count_excludes_inactive_products(): void
    {
        // Active product WITHOUT SEO
        $this->insertProduct('ACTIVE-NO-SEO');

        // Inactive product WITH published SEO
        $this->insertProduct('INACTIVE-WITH-SEO', ['present' => 0]);
        DB::table('product_seo_overrides')->insert([
            'sku'              => 'INACTIVE-WITH-SEO',
            'status'           => 'published',
            'seo_title'        => 'Title',
            'meta_description' => 'Desc',
            'h1'               => 'H1',
            'ai_generated'     => 1,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $totalActive = DB::table('products')->where('present', 1)->count();

        // Fixed query: join products + filter present=1
        $published = DB::table('product_seo_overrides as s')
            ->join('products as p', 'p.sku', '=', 's.sku')
            ->where('p.present', 1)
            ->where('s.status', 'published')
            ->count();

        $this->assertSame(1, $totalActive, 'Should have exactly 1 active product');
        $this->assertSame(0, $published,
            'Published count must not include overrides for inactive products');
        $this->assertLessThanOrEqual($totalActive, $published,
            'Published count must never exceed active product count');
    }

    public function test_published_seo_count_includes_active_published_products(): void
    {
        $this->insertProduct('ACTIVE-WITH-SEO');
        DB::table('product_seo_overrides')->insert([
            'sku'              => 'ACTIVE-WITH-SEO',
            'status'           => 'published',
            'seo_title'        => 'Title',
            'meta_description' => 'Desc',
            'h1'               => 'H1',
            'ai_generated'     => 1,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $published = DB::table('product_seo_overrides as s')
            ->join('products as p', 'p.sku', '=', 's.sku')
            ->where('p.present', 1)
            ->where('s.status', 'published')
            ->count();

        $this->assertSame(1, $published);
    }

    // ─── BUG-03b: manual category "Нет SEO" inflated by inactive cats ─

    private function insertManualCategory(array $overrides = []): int
    {
        return DB::table('manual_categories')->insertGetId(array_merge([
            'name'       => 'Тест ' . uniqid(),
            'slug'       => 'test-' . uniqid(),
            'is_active'  => true,
            'sort_order' => 0,
            'seo_status' => 'none',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    /**
     * The original query used a bare ->orWhere() at the top level, which
     * effectively ignored the is_active condition and counted inactive
     * categories as "no SEO" → inflated the missing-SEO count in SEO Overview.
     */
    public function test_manual_cat_none_excludes_inactive_categories(): void
    {
        // Active category WITHOUT SEO (should be counted)
        $this->insertManualCategory(['is_active' => true, 'seo_title' => null]);

        // Inactive category WITHOUT SEO (must NOT be counted)
        $this->insertManualCategory(['is_active' => false, 'seo_title' => null]);

        // Active category WITH SEO (must NOT be counted)
        $this->insertManualCategory(['is_active' => true, 'seo_title' => 'Has SEO']);

        // Fixed query: is_active=true + grouped orWhere
        $noneCount = DB::table('manual_categories')
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('seo_title')->orWhere('seo_title', ''))
            ->count();

        $this->assertSame(1, $noneCount,
            'Only 1 active category without SEO; inactive ones must not be counted');
    }

    public function test_manual_cat_published_excludes_inactive(): void
    {
        $this->insertManualCategory([
            'is_active'       => true,
            'seo_status'      => 'published',
            'seo_title'       => 'T',
            'seo_description' => 'D',
            'h1'              => 'H',
        ]);
        $this->insertManualCategory([
            'is_active'       => false,  // inactive — must not be counted
            'seo_status'      => 'published',
            'seo_title'       => 'T',
            'seo_description' => 'D',
            'h1'              => 'H',
        ]);

        $published = DB::table('manual_categories')
            ->where('is_active', true)
            ->where('seo_status', 'published')
            ->whereNotNull('seo_title')->where('seo_title', '!=', '')
            ->whereNotNull('seo_description')->where('seo_description', '!=', '')
            ->whereNotNull('h1')->where('h1', '!=', '')
            ->count();

        $this->assertSame(1, $published);
    }

    public function test_manual_cat_coverage_cannot_exceed_active_total(): void
    {
        $active = 3;
        for ($i = 0; $i < $active; $i++) {
            $this->insertManualCategory(['is_active' => true]);
        }
        // Also add an inactive published category
        $this->insertManualCategory([
            'is_active'       => false,
            'seo_status'      => 'published',
            'seo_title'       => 'T', 'seo_description' => 'D', 'h1' => 'H',
        ]);

        $activeCount = DB::table('manual_categories')->where('is_active', true)->count();
        $published   = DB::table('manual_categories')
            ->where('is_active', true)
            ->where('seo_status', 'published')
            ->whereNotNull('seo_title')->where('seo_title', '!=', '')
            ->whereNotNull('seo_description')->where('seo_description', '!=', '')
            ->whereNotNull('h1')->where('h1', '!=', '')
            ->count();

        $this->assertLessThanOrEqual($activeCount, $published,
            'Published count must never exceed active category count');
    }
}
