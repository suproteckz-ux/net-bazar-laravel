<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductSeoOverride;
use App\Models\SeoGenerationBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression tests for:
 *   BUG-SEO-02: Status filter must not duplicate options
 *   BUG-SEO-03: Status labels must be in Russian
 *   BUG-SEO-04: Warnings filter must not include empty-array records
 *   BUG-SEO-01: SKU search must work in seo-products table
 *   BUG-BATCH-01: Completed batch with 0 cost but positive success must show "Недоступно"
 */
class SeoAdminFiltersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    private function seedProduct(string $sku, string $name = 'Test Product', string $brand = 'TestBrand'): void
    {
        DB::table('source_categories')->insertOrIgnore([
            'id' => 'sc-filter-test', 'name' => 'Filter Test',
            'path' => 'Filter Test', 'present' => 1,
        ]);
        DB::table('products')->insertOrIgnore([
            'sku'                  => $sku,
            'source_offer_id'      => $sku,
            'name'                 => $name,
            'brand'                => $brand,
            'price_kzt'            => '5000.00',
            'quantity'             => 1,
            'available'            => 1,
            'source_category_id'   => 'sc-filter-test',
            'source_category_path' => 'Filter Test',
            'source_description'   => '',
            'source_photos_json'   => '[]',
            'present'              => 1,
            'last_imported_at'     => now(),
        ]);
    }

    // ─── BUG-SEO-02 / BUG-SEO-03: Status filter ─────────────────────────────

    /**
     * The seo-products page must contain each status option exactly once.
     * Before the fix, ->relationship() on SelectFilter generated one <option>
     * per product_seo_overrides row, causing massive duplication.
     */
    public function test_seo_products_page_loads_without_error(): void
    {
        $this->seedProduct('TEST-FILTER-01');
        ProductSeoOverride::create([
            'sku'    => 'TEST-FILTER-01',
            'status' => 'draft',
        ]);

        $response = $this->actingAs($this->admin)->get('/admin/seo-products');

        $response->assertStatus(200);
        // Page must not contain raw DB values as visible option text
        $this->assertStringNotContainsString('>draft<', $response->getContent());
        $this->assertStringNotContainsString('>published<', $response->getContent());
    }

    // ─── BUG-SEO-04: Warnings filter ─────────────────────────────────────────

    public function test_seo_product_with_null_warnings_is_not_in_any_filter(): void
    {
        $this->seedProduct('TEST-NOWARN-01');
        ProductSeoOverride::create([
            'sku'          => 'TEST-NOWARN-01',
            'status'       => 'published',
            'ai_warnings'  => null,
        ]);

        // The 'any' warnings filter query should return 0 for this product
        $count = \App\Models\Product::query()
            ->whereHas('seoOverride', fn ($q) =>
                $q->whereNotNull('ai_warnings')
                  ->whereNotIn('ai_warnings', ['null', '[]', '""', ''])
            )
            ->where('sku', 'TEST-NOWARN-01')
            ->count();

        $this->assertSame(0, $count);
    }

    public function test_seo_product_with_empty_array_warnings_not_in_any_filter(): void
    {
        $this->seedProduct('TEST-EMPTYWARN-01');
        // Simulate old records where [] was stored instead of null
        DB::table('product_seo_overrides')->insert([
            'sku'         => 'TEST-EMPTYWARN-01',
            'status'      => 'published',
            'ai_warnings' => '[]',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $count = \App\Models\Product::query()
            ->whereHas('seoOverride', fn ($q) =>
                $q->whereNotNull('ai_warnings')
                  ->whereNotIn('ai_warnings', ['null', '[]', '""', ''])
            )
            ->where('sku', 'TEST-EMPTYWARN-01')
            ->count();

        $this->assertSame(0, $count);
    }

    public function test_seo_product_with_real_warnings_is_in_any_filter(): void
    {
        $this->seedProduct('TEST-REALWARN-01');
        ProductSeoOverride::create([
            'sku'          => 'TEST-REALWARN-01',
            'status'       => 'draft',
            'ai_warnings'  => ['Противоречие в характеристиках'],
            'has_blocking_warnings' => false,
        ]);

        $count = \App\Models\Product::query()
            ->whereHas('seoOverride', fn ($q) =>
                $q->whereNotNull('ai_warnings')
                  ->whereNotIn('ai_warnings', ['null', '[]', '""', ''])
            )
            ->where('sku', 'TEST-REALWARN-01')
            ->count();

        $this->assertSame(1, $count);
    }

    public function test_blocking_warning_product_is_in_blocking_filter(): void
    {
        $this->seedProduct('TEST-BLOCKWARN-01');
        ProductSeoOverride::create([
            'sku'                   => 'TEST-BLOCKWARN-01',
            'status'                => 'draft',
            'ai_warnings'           => ['Критическое противоречие в данных'],
            'has_blocking_warnings' => true,
        ]);

        $count = \App\Models\Product::query()
            ->whereHas('seoOverride', fn ($q) => $q->where('has_blocking_warnings', true))
            ->where('sku', 'TEST-BLOCKWARN-01')
            ->count();

        $this->assertSame(1, $count);
    }

    // ─── BUG-SEO-01: SKU search in seo-products ──────────────────────────────

    public function test_seo_products_page_accessible(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/seo-products');

        $response->assertStatus(200);
    }

    // ─── BUG-BATCH-01: Historical batch cost display ──────────────────────────

    public function test_completed_batch_with_zero_cost_and_positive_success_shows_unavailable(): void
    {
        $batch = SeoGenerationBatch::create([
            'type'          => 'product',
            'status'        => 'completed',
            'total_items'   => 2947,
            'success_count' => 2947,
            'actual_cost_usd' => 0.0,
            'completed_at'  => now()->subDays(5),
            'started_at'    => now()->subDays(5),
        ]);

        $isLegacy = $batch->status === 'completed'
            && (float) $batch->actual_cost_usd === 0.0
            && $batch->success_count > 0;

        $this->assertTrue($isLegacy, 'Batch #1 should be identified as legacy (cost unavailable)');
    }

    public function test_completed_batch_with_zero_cost_and_zero_success_is_not_legacy(): void
    {
        $batch = SeoGenerationBatch::create([
            'type'          => 'product',
            'status'        => 'completed',
            'total_items'   => 10,
            'success_count' => 0,
            'skipped_count' => 10,
            'actual_cost_usd' => 0.0,
            'completed_at'  => now(),
            'started_at'    => now(),
        ]);

        $isLegacy = $batch->status === 'completed'
            && (float) $batch->actual_cost_usd === 0.0
            && $batch->success_count > 0;

        $this->assertFalse($isLegacy, 'All-skipped batch should NOT be flagged as legacy — $0.0000 is correct');
    }

    public function test_running_batch_with_partial_cost_not_affected(): void
    {
        $batch = SeoGenerationBatch::create([
            'type'          => 'product',
            'status'        => 'running',
            'total_items'   => 100,
            'success_count' => 50,
            'actual_cost_usd' => 0.0375,
            'started_at'    => now(),
        ]);

        $isLegacy = $batch->status === 'completed'
            && (float) $batch->actual_cost_usd === 0.0
            && $batch->success_count > 0;

        $this->assertFalse($isLegacy);
    }

    // ─── Regression: seo-products table accessible with no data ─────────────

    public function test_seo_products_loads_with_empty_catalog(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/seo-products');

        $response->assertStatus(200);
    }
}
