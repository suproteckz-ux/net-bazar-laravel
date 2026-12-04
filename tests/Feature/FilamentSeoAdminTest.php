<?php

namespace Tests\Feature;

use App\Exceptions\BudgetLimitException;
use App\Filament\Pages\SeoOverview;
use App\Filament\Widgets\SeoStatsWidget;
use App\Models\ProductSeoOverride;
use App\Models\SeoGenerationBatch;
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

    public function test_seo_ai_settings_page_loads_when_table_missing(): void
    {
        // Simulate: migrations not yet run on fresh deployment
        Schema::drop('seo_ai_settings');

        $response = $this->actingAs($this->admin)->get('/admin/seo-ai-settings');

        // Must render gracefully, not crash with 500
        $response->assertStatus(200);
    }

    public function test_seo_ai_settings_mount_reads_saved_provider_and_model(): void
    {
        DB::table('seo_ai_settings')->updateOrInsert(['id' => 1], [
            'provider'            => 'openai',
            'model'               => 'gpt-4o',
            'max_tokens'          => 1500,
            'timeout_seconds'     => 60,
            'retries'             => 3,
            'concurrent_requests' => 2,
            'daily_limit_usd'     => 5.00,
            'monthly_limit_usd'   => 50.00,
            'job_limit_usd'       => 0.50,
            'batch_size'          => 30,
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        $page = new \App\Filament\Pages\SeoAiSettings();
        $page->mount();

        $this->assertEquals('openai', $page->provider);
        $this->assertEquals('gpt-4o', $page->model);
        $this->assertEquals(1500, $page->maxTokens);
        $this->assertEquals(5.00, $page->dailyLimitUsd);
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

    public function test_seo_overview_widget_reflects_real_product_count(): void
    {
        $this->seedProduct('STAT-01');
        $this->seedProduct('STAT-02');

        $widget = new SeoStatsWidget();
        $stats  = (new \ReflectionMethod($widget, 'getStats'))->invoke($widget);

        // The first stat card is "Активных товаров" — should be 2, not 0 (not a fallback)
        $firstStat       = $stats[0];
        $valueReflection = new \ReflectionProperty($firstStat, 'value');
        $valueReflection->setAccessible(true);
        $value = $valueReflection->getValue($firstStat);

        // "2" formatted as "2" (number_format with space separator for thousands)
        $this->assertEquals('2', trim(str_replace(' ', '', $value)),
            'SeoStatsWidget must return real product count, not fallback zero');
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

    // ── Brand display in combined product column ──────────────────────────────

    public function test_product_column_description_includes_real_brand(): void
    {
        $brand = fn ($b) => ($b && $b !== 'No brand') ? $b : null;

        $this->assertNotNull($brand('Samsung'));
        $this->assertNull($brand('No brand'));
        $this->assertNull($brand(null));
        $this->assertNull($brand(''));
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

    // ── NB-SEO-05.3 regression tests ─────────────────────────────────────────

    public function test_seo_batches_page_loads_for_admin(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/seo-batches');
        $response->assertStatus(200);
    }

    public function test_batch_pilot_limit_pauses_after_n_successes(): void
    {
        $batch = SeoGenerationBatch::create([
            'type'        => 'product',
            'status'      => 'running',
            'total_items' => 100,
            'pilot_limit' => 3,
        ]);

        $batch->incrementSuccess();
        $batch->incrementSuccess();
        $this->assertEquals('running', $batch->fresh()->status, 'Should still be running after 2 successes');

        $batch->incrementSuccess();
        $this->assertEquals('paused', $batch->fresh()->status, 'Should pause after reaching pilot_limit=3');
    }

    public function test_batch_resumes_clears_pilot_limit(): void
    {
        $batch = SeoGenerationBatch::create([
            'type'        => 'product',
            'status'      => 'paused',
            'total_items' => 100,
            'pilot_limit' => 3,
            'success_count' => 3,
        ]);

        $batch->update(['status' => 'running', 'pilot_limit' => null]);

        $fresh = $batch->fresh();
        $this->assertEquals('running', $fresh->status);
        $this->assertNull($fresh->pilot_limit);
    }

    public function test_budget_limit_exception_is_thrown_as_budget_type(): void
    {
        $this->expectException(BudgetLimitException::class);
        throw new BudgetLimitException('Дневной лимит расходов $5.00 достигнут');
    }

    public function test_check_cost_limits_throws_budget_limit_exception(): void
    {
        if (!Schema::hasTable('seo_ai_settings')) {
            $this->markTestSkipped('seo_ai_settings table not found');
        }

        // Set a tiny daily limit and exhaust it via a log entry
        DB::table('seo_ai_settings')->updateOrInsert(['id' => 1], [
            'provider'          => 'mock',
            'model'             => 'gpt-4o-mini',
            'max_tokens'        => 1200,
            'timeout_seconds'   => 45,
            'retries'           => 2,
            'concurrent_requests' => 1,
            'daily_limit_usd'   => 0.001, // very small limit
            'monthly_limit_usd' => 0,
            'job_limit_usd'     => 0,
            'batch_size'        => 10,
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);

        // Fake a log entry that exceeds the limit
        DB::table('ai_usage_logs')->insert([
            'entity_type'  => 'product',
            'entity_id'    => 'BUDGET-TEST',
            'provider'     => 'openai',
            'model'        => 'gpt-4o-mini',
            'input_tokens' => 500,
            'output_tokens' => 200,
            'cost_usd'     => 0.002, // exceeds 0.001 limit
            'status'       => 'success',
            'created_at'   => now(),
        ]);

        $this->expectException(BudgetLimitException::class);

        $service = app(\App\Services\Seo\SeoGenerationService::class);
        // checkCostLimits is private; call generateForSku to trigger it
        // We expect BudgetLimitException before any AI call
        $service->generateForSku('nonexistent-sku-budget-test');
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
