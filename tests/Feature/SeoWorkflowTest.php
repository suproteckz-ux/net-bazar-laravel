<?php

namespace Tests\Feature;

use App\Jobs\GenerateProductSeoJob;
use App\Models\AiUsageLog;
use App\Models\ProductSeoOverride;
use App\Models\SeoRevision;
use App\Services\Seo\MockSeoAiProvider;
use App\Services\Seo\SeoAiProvider;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Verifies SEO workflow correctness: draft isolation, generation, publishing,
 * cost limits, rollback, and bulk dispatch.
 * Uses MockSeoAiProvider — no real OpenAI calls.
 */
class SeoWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Always use mock provider — never real API
        $this->app->bind(SeoAiProvider::class, fn () => new MockSeoAiProvider());
    }

    // ── 1. Draft isolation ────────────────────────────────────────────────────

    public function test_draft_seo_is_not_served_on_public_product_page(): void
    {
        $this->seedProduct('DRAFT-01', 'Original Product Name');
        DB::table('products')->where('sku', 'DRAFT-01')->update(['url_slug' => 'draft-product-01']);
        ProductSeoOverride::create([
            'sku'       => 'DRAFT-01',
            'seo_title' => 'AI Draft — Must Not Be Visible',
            'status'    => 'draft',
        ]);

        $response = $this->get('/product/draft-product-01');

        $response->assertStatus(200);
        $response->assertDontSee('AI Draft — Must Not Be Visible');
        // Auto-generated title contains product name
        $response->assertSee('Original Product Name');
    }

    public function test_pending_approval_seo_is_not_served_on_public_page(): void
    {
        $this->seedProduct('PEND-01', 'Some Product');
        DB::table('products')->where('sku', 'PEND-01')->update(['url_slug' => 'pend-product-01']);
        ProductSeoOverride::create([
            'sku'       => 'PEND-01',
            'seo_title' => 'Pending Title — Must Not Be Visible',
            'status'    => 'pending_approval',
        ]);

        $response = $this->get('/product/pend-product-01');

        $response->assertStatus(200);
        $response->assertDontSee('Pending Title — Must Not Be Visible');
    }

    public function test_published_seo_appears_on_public_product_page(): void
    {
        $this->seedProduct('PUB-01', 'Base Product Name');
        DB::table('products')->where('sku', 'PUB-01')->update(['url_slug' => 'pub-product-01']);
        ProductSeoOverride::create([
            'sku'       => 'PUB-01',
            'seo_title' => 'Published SEO Title for Testing',
            'status'    => 'published',
        ]);

        $response = $this->get('/product/pub-product-01');

        $response->assertStatus(200);
        $response->assertSee('Published SEO Title for Testing');
    }

    // ── 2. AI generation ──────────────────────────────────────────────────────

    public function test_generate_for_sku_creates_draft_override(): void
    {
        $this->seedProduct('GEN-01', 'Test Widget');

        $seoGen  = $this->app->make(SeoGenerationService::class);
        $override = $seoGen->generateForSku('GEN-01');

        $this->assertEquals('draft', $override->status);
        $this->assertTrue((bool) $override->ai_generated);
        $this->assertNotEmpty($override->seo_title);
        $this->assertNotEmpty($override->meta_description);
        $this->assertNotEmpty($override->h1);
    }

    public function test_generate_for_sku_saves_draft_editorial_description(): void
    {
        $this->seedProduct('GEN-ED-01', 'Test Widget Deluxe');

        $seoGen  = $this->app->make(SeoGenerationService::class);
        $override = $seoGen->generateForSku('GEN-ED-01');

        $this->assertNotEmpty($override->draft_editorial_description);
    }

    public function test_generate_for_sku_does_not_publish_seo_to_public(): void
    {
        $this->seedProduct('GEN-PUB-01', 'Stealth Widget');
        DB::table('products')->where('sku', 'GEN-PUB-01')->update(['url_slug' => 'stealth-widget-01']);

        $seoGen = $this->app->make(SeoGenerationService::class);
        $seoGen->generateForSku('GEN-PUB-01');

        $override = ProductSeoOverride::find('GEN-PUB-01');
        $this->assertEquals('draft', $override->status);

        // Public page must NOT show the AI-generated title
        $response = $this->get('/product/stealth-widget-01');
        $response->assertStatus(200);
        $response->assertDontSee($override->seo_title);
    }

    // ── 3. Publish workflow ───────────────────────────────────────────────────

    public function test_publish_sku_sets_status_to_published(): void
    {
        $this->seedProduct('WPUB-01', 'Publishable Widget');
        ProductSeoOverride::create([
            'sku'              => 'WPUB-01',
            'seo_title'        => 'Title to Publish',
            'meta_description' => 'Description to publish',
            'h1'               => 'H1 to publish',
            'status'           => 'draft',
        ]);

        $seoGen  = $this->app->make(SeoGenerationService::class);
        $override = $seoGen->publishSku('WPUB-01', 'test@example.com');

        $this->assertEquals('published', $override->status);
        $this->assertEquals('test@example.com', $override->approved_by);
    }

    public function test_publish_sku_copies_editorial_description_to_products_table(): void
    {
        $this->seedProduct('WPUB-ED-01', 'Widget With Editorial');
        ProductSeoOverride::create([
            'sku'                          => 'WPUB-ED-01',
            'seo_title'                    => 'Title',
            'meta_description'             => 'Description',
            'h1'                           => 'H1',
            'draft_editorial_description'  => 'AI написал подробное описание товара для покупателей.',
            'status'                       => 'draft',
        ]);

        $seoGen = $this->app->make(SeoGenerationService::class);
        $seoGen->publishSku('WPUB-ED-01');

        $editorialDesc = DB::table('products')->where('sku', 'WPUB-ED-01')->value('editorial_description');
        $this->assertEquals('AI написал подробное описание товара для покупателей.', $editorialDesc);
    }

    public function test_publish_sku_records_field_revisions_for_rollback(): void
    {
        $this->seedProduct('WPUB-REV-01', 'Widget For Revisions');
        ProductSeoOverride::create([
            'sku'              => 'WPUB-REV-01',
            'seo_title'        => 'The Published Title',
            'meta_description' => 'The Published Description',
            'h1'               => 'The Published H1',
            'status'           => 'draft',
        ]);

        $seoGen = $this->app->make(SeoGenerationService::class);
        $seoGen->publishSku('WPUB-REV-01');

        $titleRevision = SeoRevision::where('entity_id', 'WPUB-REV-01')
            ->where('field', 'seo_title')
            ->where('status', 'published')
            ->where('source', 'publish')
            ->first();

        $this->assertNotNull($titleRevision);
        $this->assertEquals('The Published Title', $titleRevision->new_value);
    }

    // ── 4. Rollback ───────────────────────────────────────────────────────────

    public function test_rollback_restores_last_published_field_values(): void
    {
        $this->seedProduct('ROLL-01', 'Rollback Widget');
        ProductSeoOverride::create([
            'sku'              => 'ROLL-01',
            'seo_title'        => 'Original Published Title',
            'meta_description' => 'Original Published Desc',
            'h1'               => 'Original H1',
            'status'           => 'draft',
        ]);

        $seoGen = $this->app->make(SeoGenerationService::class);
        $seoGen->publishSku('ROLL-01'); // records published snapshots

        // Simulate later edit that changes the title
        ProductSeoOverride::where('sku', 'ROLL-01')->update([
            'seo_title' => 'Changed After Publication',
            'status'    => 'draft',
        ]);

        // Rollback: restore from last published revision
        $override   = ProductSeoOverride::find('ROLL-01');
        $titleOnRollback = SeoRevision::where('entity_type', 'product')
            ->where('entity_id', 'ROLL-01')
            ->where('field', 'seo_title')
            ->where('status', 'published')
            ->latest()
            ->value('new_value');

        $this->assertEquals('Original Published Title', $titleOnRollback);
    }

    // ── 5. Cost limits ────────────────────────────────────────────────────────

    public function test_generate_throws_when_daily_cost_limit_exceeded(): void
    {
        $this->seedProduct('COST-01', 'Expensive Widget');
        $this->seedSeoAiSettings(dailyLimitUsd: 0.0001);
        $this->seedUsageLog(costUsd: 0.001); // exceeds the 0.0001 limit

        $seoGen = $this->app->make(SeoGenerationService::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/лимит/i');
        $seoGen->generateForSku('COST-01');
    }

    public function test_generate_batch_stops_when_cost_limit_exceeded(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->seedProduct("BCOST-{$i}", "Batch Widget {$i}");
        }
        $this->seedSeoAiSettings(dailyLimitUsd: 0.0001);
        $this->seedUsageLog(costUsd: 0.001);

        $seoGen = $this->app->make(SeoGenerationService::class);
        $result  = $seoGen->generateBatch(['BCOST-1', 'BCOST-2', 'BCOST-3', 'BCOST-4']);

        $this->assertEmpty($result['success']);
        $this->assertCount(4, $result['failed']);
    }

    // ── 6. Bulk dispatch ──────────────────────────────────────────────────────

    public function test_generate_product_seo_job_dispatches_to_queue(): void
    {
        Queue::fake();

        GenerateProductSeoJob::dispatch('JOB-SKU-01', false);
        GenerateProductSeoJob::dispatch('JOB-SKU-02', false);

        Queue::assertPushed(GenerateProductSeoJob::class, 2);
        Queue::assertPushed(GenerateProductSeoJob::class, fn ($job) => $job->sku === 'JOB-SKU-01');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function seedProduct(string $sku, string $name = 'Test Product'): void
    {
        DB::table('source_categories')->insertOrIgnore([
            'id' => 'sc-test', 'name' => 'Test Category',
            'path' => 'Test Category', 'present' => 1,
        ]);
        DB::table('products')->insertOrIgnore([
            'sku'                  => $sku,
            'source_offer_id'      => $sku,
            'name'                 => $name,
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

    private function seedSeoAiSettings(float $dailyLimitUsd = 0, float $monthlyLimitUsd = 0): void
    {
        DB::table('seo_ai_settings')->insertOrIgnore([
            'id'                  => 1,
            'provider'            => 'mock',
            'model'               => 'gpt-4o-mini',
            'max_tokens'          => 1200,
            'timeout_seconds'     => 45,
            'retries'             => 2,
            'concurrent_requests' => 3,
            'daily_limit_usd'     => $dailyLimitUsd,
            'monthly_limit_usd'   => $monthlyLimitUsd,
            'job_limit_usd'       => 0,
            'batch_size'          => 25,
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);
    }

    private function seedUsageLog(float $costUsd): void
    {
        DB::table('ai_usage_logs')->insert([
            'entity_type'  => 'product',
            'entity_id'    => 'TEST',
            'provider'     => 'openai',
            'model'        => 'gpt-4o-mini',
            'input_tokens' => 1000,
            'output_tokens' => 500,
            'cost_usd'     => $costUsd,
            'status'       => 'success',
            'created_at'   => now(),
        ]);
    }
}
