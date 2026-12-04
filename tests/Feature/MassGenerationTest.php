<?php

namespace Tests\Feature;

use App\Jobs\GenerateProductSeoJob;
use App\Models\AiUsageLog;
use App\Models\ProductSeoOverride;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\MockSeoAiProvider;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MassGenerationTest extends TestCase
{
    use RefreshDatabase;

    private function seedProduct(string $sku, bool $present = true): void
    {
        DB::table('source_categories')->insertOrIgnore([
            'id' => 'sc-mass', 'name' => 'Mass Test Cat',
            'path' => 'Mass Test Cat', 'present' => 1,
        ]);
        DB::table('products')->insertOrIgnore([
            'sku'                  => $sku,
            'source_offer_id'      => $sku,
            'name'                 => 'Mass Product ' . $sku,
            'brand'                => 'MassBrand',
            'price_kzt'            => '10000.00',
            'quantity'             => 5,
            'available'            => 1,
            'source_category_id'   => 'sc-mass',
            'source_category_path' => 'Mass Test Cat',
            'source_description'   => '',
            'source_photos_json'   => '[]',
            'present'              => $present ? 1 : 0,
            'last_imported_at'     => now(),
        ]);
    }

    private function seoService(): SeoGenerationService
    {
        return new SeoGenerationService(new MockSeoAiProvider());
    }

    // ─────────────────────────────────────────────────────────────────
    // SeoGenerationBatch model
    // ─────────────────────────────────────────────────────────────────

    public function test_batch_creation_stores_expected_fields(): void
    {
        $batch = SeoGenerationBatch::create([
            'type'               => 'product',
            'status'             => 'running',
            'total_items'        => 10,
            'estimated_cost_usd' => 0.0075,
            'filter_description' => 'Без SEO · 10 товаров',
            'started_by'         => 'admin@test.com',
            'started_at'         => now(),
        ]);

        $this->assertDatabaseHas('seo_generation_batches', [
            'id'          => $batch->id,
            'type'        => 'product',
            'status'      => 'running',
            'total_items' => 10,
        ]);
    }

    public function test_batch_completes_when_all_items_processed(): void
    {
        $batch = SeoGenerationBatch::create([
            'type'        => 'product',
            'status'      => 'running',
            'total_items' => 2,
        ]);

        $batch->incrementSuccess();
        $this->assertEquals('running', $batch->fresh()->status);

        $batch->incrementSuccess();
        $this->assertEquals('completed', $batch->fresh()->status);
        $this->assertNotNull($batch->fresh()->completed_at);
    }

    public function test_batch_marked_failed_when_all_items_error(): void
    {
        $batch = SeoGenerationBatch::create([
            'type'        => 'product',
            'status'      => 'running',
            'total_items' => 2,
        ]);

        $batch->incrementError();
        $batch->incrementError();

        $this->assertEquals('failed', $batch->fresh()->status);
    }

    public function test_batch_completes_with_mixed_success_and_skip(): void
    {
        $batch = SeoGenerationBatch::create([
            'type'        => 'product',
            'status'      => 'running',
            'total_items' => 3,
        ]);

        $batch->incrementSuccess();
        $batch->incrementSkipped();
        $batch->incrementSkipped();

        $fresh = $batch->fresh();
        $this->assertEquals('completed', $fresh->status);
        $this->assertEquals(1, $fresh->success_count);
        $this->assertEquals(2, $fresh->skipped_count);
    }

    public function test_progress_percent_calculation(): void
    {
        $batch = SeoGenerationBatch::create([
            'type'        => 'product',
            'status'      => 'running',
            'total_items' => 4,
        ]);

        $batch->success_count = 2;
        $this->assertEquals(50, $batch->progressPercent());
    }

    // ─────────────────────────────────────────────────────────────────
    // GenerateProductSeoJob — batch tracking
    // ─────────────────────────────────────────────────────────────────

    public function test_job_increments_success_on_completion(): void
    {
        $this->seedProduct('JBATCH01');

        $batch = SeoGenerationBatch::create([
            'type'        => 'product',
            'status'      => 'running',
            'total_items' => 1,
        ]);

        $job = new GenerateProductSeoJob('JBATCH01', false, $batch->id);
        $job->handle($this->seoService());

        $this->assertEquals(1, $batch->fresh()->success_count);
        $this->assertEquals('completed', $batch->fresh()->status);
    }

    public function test_job_increments_skipped_for_complete_published_seo(): void
    {
        $this->seedProduct('JSKIP01');

        // Create a complete published SEO override
        ProductSeoOverride::create([
            'sku'              => 'JSKIP01',
            'seo_title'        => 'Complete title',
            'meta_description' => 'Complete description for the test product',
            'h1'               => 'Complete H1',
            'status'           => 'published',
        ]);

        $batch = SeoGenerationBatch::create([
            'type'        => 'product',
            'status'      => 'running',
            'total_items' => 1,
        ]);

        $job = new GenerateProductSeoJob('JSKIP01', false, $batch->id);
        $job->handle($this->seoService());

        $this->assertEquals(1, $batch->fresh()->skipped_count);
        $this->assertEquals(0, $batch->fresh()->success_count);
    }

    public function test_job_does_not_skip_incomplete_published_seo(): void
    {
        $this->seedProduct('JNOSKIP01');

        // Partial SEO — missing meta_description → not complete → should NOT skip
        ProductSeoOverride::create([
            'sku'       => 'JNOSKIP01',
            'seo_title' => 'Title only',
            'status'    => 'published',
        ]);

        $batch = SeoGenerationBatch::create([
            'type'        => 'product',
            'status'      => 'running',
            'total_items' => 1,
        ]);

        $job = new GenerateProductSeoJob('JNOSKIP01', false, $batch->id);
        $job->handle($this->seoService());

        // Mock generates successfully, so success_count increments (not skipped)
        $this->assertEquals(1, $batch->fresh()->success_count);
        $this->assertEquals(0, $batch->fresh()->skipped_count);
    }

    public function test_job_works_without_batch_id(): void
    {
        $this->seedProduct('JNOBATCH01');

        $job = new GenerateProductSeoJob('JNOBATCH01', false, null);
        $job->handle($this->seoService());

        $this->assertDatabaseHas('product_seo_overrides', ['sku' => 'JNOBATCH01']);
    }

    // ─────────────────────────────────────────────────────────────────
    // Budget reservation — AiUsageLog::todayCostUsd()
    // ─────────────────────────────────────────────────────────────────

    public function test_fresh_reserved_cost_included_in_today_cost(): void
    {
        // Insert a fresh reservation — should count toward today's budget
        DB::table('ai_usage_logs')->insert([
            'entity_type'  => 'product',
            'entity_id'    => 'RESERVE01',
            'provider'     => 'openai',
            'model'        => 'gpt-4o-mini',
            'input_tokens' => 0,
            'output_tokens' => 0,
            'cost_usd'     => 0.001,
            'status'       => 'reserved',
            'created_at'   => now(),
        ]);

        $cost = AiUsageLog::todayCostUsd();
        $this->assertGreaterThan(0.0, $cost);
    }

    public function test_stale_reserved_cost_excluded_from_today_cost(): void
    {
        // Insert only a stale (> 5 min old) reservation — must NOT count toward budget
        DB::table('ai_usage_logs')->insert([
            'entity_type'  => 'product',
            'entity_id'    => 'RESERVE_OLD',
            'provider'     => 'openai',
            'model'        => 'gpt-4o-mini',
            'input_tokens' => 0,
            'output_tokens' => 0,
            'cost_usd'     => 50.0,
            'status'       => 'reserved',
            'created_at'   => now()->subMinutes(10),
        ]);

        $cost = AiUsageLog::todayCostUsd();
        $this->assertEquals(0.0, $cost, 'Stale (>5 min) reservations must not count toward budget limit');
    }

    public function test_success_cost_always_counted(): void
    {
        DB::table('ai_usage_logs')->insert([
            'entity_type'  => 'product',
            'entity_id'    => 'SUCCESS01',
            'provider'     => 'openai',
            'model'        => 'gpt-4o-mini',
            'input_tokens' => 500,
            'output_tokens' => 300,
            'cost_usd'     => 0.00025,
            'status'       => 'success',
            'created_at'   => now(),
        ]);

        $cost = AiUsageLog::todayCostUsd();
        $this->assertEqualsWithDelta(0.00025, $cost, 0.0001);
    }

    // ─────────────────────────────────────────────────────────────────
    // MockSeoAiProvider — category generation
    // ─────────────────────────────────────────────────────────────────

    public function test_mock_provider_generates_category_seo(): void
    {
        $mock   = new MockSeoAiProvider();
        $result = $mock->generateCategorySeo([
            'name'            => 'Кресла',
            'path'            => 'Мебель / Офис / Кресла',
            'product_count'   => 142,
            'sample_products' => ['Кресло AMF Pineapple', 'Кресло Riel'],
        ]);

        $this->assertArrayHasKey('seo_title', $result);
        $this->assertArrayHasKey('meta_description', $result);
        $this->assertArrayHasKey('h1', $result);
        $this->assertArrayHasKey('editorial_description', $result);
        $this->assertArrayHasKey('warnings', $result);
        $this->assertArrayHasKey('missing_information', $result);
        $this->assertStringContainsString('Кресла', $result['seo_title']);
    }

    // ─────────────────────────────────────────────────────────────────
    // SeoGenerationService — generateForCategory
    // ─────────────────────────────────────────────────────────────────

    public function test_generate_for_category_creates_override_row(): void
    {
        // kaspi_categories has no timestamps; source_id is NOT NULL
        DB::table('kaspi_categories')->insertOrIgnore([
            'id'        => '999901',
            'name'      => 'Тестовая категория',
            'path'      => 'Тест / Тестовая категория',
            'source_id' => 'src-999901',
        ]);

        $this->seoService()->generateForCategory('999901');

        $this->assertDatabaseHas('kaspi_category_overrides', [
            'category_id'      => '999901',
            'seo_ai_generated' => 1,
            'seo_status'       => 'draft',
        ]);

        $row = DB::table('kaspi_category_overrides')->where('category_id', '999901')->first();
        $this->assertNotEmpty($row->seo_title);
        $this->assertNotEmpty($row->h1);
    }

    public function test_generate_for_category_throws_for_unknown_id(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->seoService()->generateForCategory('nonexistent-category-id');
    }

    // ─────────────────────────────────────────────────────────────────
    // Approve / Publish bulk action — SeoGenerationService
    // ─────────────────────────────────────────────────────────────────

    public function test_publish_sku_requires_non_empty_draft(): void
    {
        $this->seedProduct('PUBEMPTY01');

        ProductSeoOverride::create([
            'sku'    => 'PUBEMPTY01',
            'status' => 'draft',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SEO данные пусты');
        $this->seoService()->publishSku('PUBEMPTY01');
    }

    public function test_publish_sku_sets_status_published(): void
    {
        $this->seedProduct('PUBFULL01');

        ProductSeoOverride::create([
            'sku'              => 'PUBFULL01',
            'seo_title'        => 'Complete title for test',
            'meta_description' => 'Complete meta description for test product',
            'h1'               => 'Complete H1 heading',
            'status'           => 'draft',  // 'approved' not in SQLite CHECK constraint
        ]);

        $result = $this->seoService()->publishSku('PUBFULL01');
        $this->assertEquals('published', $result->status);
    }
}
