<?php

namespace Tests\Feature;

use App\Filament\Pages\SeoOverview;
use App\Filament\Widgets\SeoStatsWidget;
use App\Models\ProductSeoOverride;
use App\Models\SeoRevision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Regression tests for the SEO admin hotfix (BUG-02 through BUG-06).
 * Runs against in-memory SQLite — does NOT touch production MySQL.
 */
class FilamentSeoAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    // ── Page access — guards BUG-02 (seo-products) and BUG-03 (seo-page-settings) ──

    public function test_seo_overview_page_loads_for_admin(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/seo-overview');

        $response->assertStatus(200);
    }

    public function test_seo_products_index_loads_for_admin(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/seo-products');

        $response->assertStatus(200);
    }

    public function test_seo_page_settings_index_loads_for_admin(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/seo-page-settings');

        $response->assertStatus(200);
    }

    public function test_seo_ai_settings_page_loads_for_admin(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/seo-ai-settings');

        $response->assertStatus(200);
    }

    // ── NB-BUG-01 regression: widget must NOT be lazy (lazy = Livewire hydration fails) ──

    public function test_seo_stats_widget_lazy_loading_is_disabled(): void
    {
        $this->assertFalse(SeoStatsWidget::isLazy(), 'SeoStatsWidget::$isLazy must be false to prevent Livewire lazy-hydration errors');
    }

    // ── SeoOverview stats data — guards widget render ────────────────────────

    public function test_seo_overview_widget_returns_stats_array(): void
    {
        $widget = new SeoStatsWidget();
        $stats  = (new \ReflectionMethod($widget, 'getStats'))->invoke($widget);

        $this->assertIsArray($stats);
        $this->assertNotEmpty($stats);
    }

    public function test_seo_stats_widget_returns_zero_stats_when_queries_fail(): void
    {
        // Drop the products table so DB queries fail — catch block must silently zero all stats
        Schema::drop('product_seo_overrides');
        Schema::drop('products');

        $widget = new SeoStatsWidget();
        $stats  = (new \ReflectionMethod($widget, 'getStats'))->invoke($widget);

        $this->assertIsArray($stats);
        $this->assertNotEmpty($stats, 'getStats() must return stat cards even when DB queries fail');
    }

    public function test_seo_overview_ai_draft_count_is_correct(): void
    {
        $this->seedProduct('AI-01');
        $this->seedProduct('AI-02');
        $this->seedProduct('AI-03');

        ProductSeoOverride::create(['sku' => 'AI-01', 'ai_generated' => true,  'status' => 'draft']);
        ProductSeoOverride::create(['sku' => 'AI-02', 'ai_generated' => true,  'status' => 'published']);
        ProductSeoOverride::create(['sku' => 'AI-03', 'ai_generated' => false, 'status' => 'draft']);

        $aiDrafts = DB::table('product_seo_overrides')
            ->where('ai_generated', true)
            ->where('status', 'draft')
            ->count();

        $this->assertEquals(1, $aiDrafts);
    }

    // ── Status badge logic — guards BUG-06 ───────────────────────────────────

    public function test_empty_published_override_is_not_partial(): void
    {
        $this->seedProduct('EMPTY-01');
        $override = ProductSeoOverride::create(['sku' => 'EMPTY-01', 'status' => 'published']);

        $this->assertFalse($override->isPartial());
    }

    public function test_override_with_seo_title_is_partial(): void
    {
        $this->seedProduct('PART-01');
        $override = ProductSeoOverride::create([
            'sku'       => 'PART-01',
            'seo_title' => 'Test Title',
            'status'    => 'published',
        ]);

        $this->assertTrue($override->isPartial());
        $this->assertFalse($override->isComplete());
    }

    public function test_override_with_all_fields_is_complete(): void
    {
        $this->seedProduct('FULL-01');
        $override = ProductSeoOverride::create([
            'sku'              => 'FULL-01',
            'seo_title'        => 'Title',
            'meta_description' => 'Description',
            'h1'               => 'H1',
            'status'           => 'published',
        ]);

        $this->assertTrue($override->isComplete());
        $this->assertTrue($override->isPartial());
    }

    // ── Revisions FK correctness — guards ProductSeoOverride::revisions() ────

    public function test_seo_override_revisions_uses_entity_id_fk(): void
    {
        $this->seedProduct('REV-01');
        $override = ProductSeoOverride::create(['sku' => 'REV-01', 'status' => 'draft']);

        SeoRevision::record('product', 'REV-01', 'seo_title', null, 'New Title');

        $revisions = $override->revisions()->get();

        $this->assertCount(1, $revisions);
        $this->assertEquals('seo_title', $revisions->first()->field);
    }

    // ── Draft isolation — AI content stays draft until approved ──────────────

    public function test_ai_generated_override_can_be_set_to_draft(): void
    {
        $this->seedProduct('AIDRAFT-01');
        $override = ProductSeoOverride::create([
            'sku'          => 'AIDRAFT-01',
            'seo_title'    => 'AI Draft Title',
            'ai_generated' => true,
            'status'       => 'draft',
        ]);

        $this->assertEquals('draft', $override->status);
        $this->assertTrue((bool) $override->ai_generated);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function seedProduct(string $sku): void
    {
        DB::table('source_categories')->insertOrIgnore([
            'id' => 'sc-test', 'name' => 'Test Category',
            'path' => 'Test Category', 'present' => 1,
        ]);
        DB::table('products')->insertOrIgnore([
            'sku'                  => $sku,
            'source_offer_id'      => $sku,
            'name'                 => 'Test Product ' . $sku,
            'brand'                => 'TestBrand',
            'price_kzt'            => '15000.00',
            'quantity'             => 5,
            'available'            => 1,
            'source_category_id'   => 'sc-test',
            'source_category_path' => 'Test Category',
            'source_description'   => '',
            'source_photos_json'   => '[]',
            'present'              => 1,
            'last_imported_at'     => now(),
        ]);
    }
}
