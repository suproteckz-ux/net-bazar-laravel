<?php

namespace Tests\Feature;

use App\Exceptions\BatchCancelledException;
use App\Jobs\GenerateProductSeoJob;
use App\Models\AiUsageLog;
use App\Models\ProductSeoOverride;
use App\Models\SeoAiSetting;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\MockSeoAiProvider;
use App\Services\Seo\SeoAiProvider;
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
        // Insert only a stale (> 10 min old) reservation — must NOT count toward budget
        DB::table('ai_usage_logs')->insert([
            'entity_type'   => 'product',
            'entity_id'     => 'RESERVE_OLD',
            'provider'      => 'openai',
            'model'         => 'gpt-4o-mini',
            'input_tokens'  => 0,
            'output_tokens' => 0,
            'cost_usd'      => 50.0,
            'status'        => 'reserved',
            'created_at'    => now()->subMinutes(15),
        ]);

        $cost = AiUsageLog::todayCostUsd();
        $this->assertEquals(0.0, $cost, 'Stale (>10 min) reservations must not count toward budget limit');
    }

    public function test_concurrent_reservation_counts_towards_batch_cap(): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \App\Models\SeoAiSetting::current()->update(['job_limit_usd'=>0.01,'model'=>'gpt-4o-mini']);
        DB::table('ai_usage_logs')->insert(['entity_type'=>'product','entity_id'=>'part1','provider'=>'openai',
            'model'=>'gpt-4o-mini','input_tokens'=>0,'output_tokens'=>0,'cost_usd'=>0.01,'seo_batch_id'=>32,'status'=>'reserved','created_at'=>now()]);
        \Illuminate\Support\Facades\Context::addHidden('seo_batch_id',32);
        try{
            $provider=new \App\Services\Seo\OpenAiSeoProvider();
            $this->expectExceptionMessage('Достигнут лимит пакетного задания SEO');
            (new \ReflectionMethod($provider,'checkAndReserve'))->invoke($provider,'product','part2','system','prompt');
        }finally{
            \Illuminate\Support\Facades\Context::forgetHidden('seo_batch_id');
            $this->assertDatabaseCount('ai_usage_logs',1);
        }
    }

    public function test_billed_rejection_is_counted_in_both_limits(): void
    {
        DB::table('ai_usage_logs')->insert([
            'entity_type'=>'autopilot-category','entity_id'=>'rejected','provider'=>'openai',
            'model'=>'gpt-4o-mini','input_tokens'=>500,'output_tokens'=>300,
            'cost_usd'=>0.0025,'status'=>'error','created_at'=>now(),
        ]);
        $this->assertEqualsWithDelta(0.0025, AiUsageLog::todayCostUsd(),0.00001);
        $this->assertEqualsWithDelta(0.0025, AiUsageLog::monthCostUsd(),0.00001);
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
        // generateForCategory writes to DRAFT columns, not live
        $this->assertNotEmpty($row->draft_seo_title);
        $this->assertNotEmpty($row->draft_h1);
        $this->assertNull($row->seo_title, 'Live seo_title must stay NULL until publishCategoryDraft() is called');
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

    // ─────────────────────────────────────────────────────────────────
    // NB-SEO-05.1 regression tests
    // ─────────────────────────────────────────────────────────────────

    public function test_job_timeout_is_300_seconds(): void
    {
        $job = new GenerateProductSeoJob('TIMEOUT01', false, null);
        $this->assertEquals(300, $job->timeout);
    }

    public function test_job_skips_generation_for_cancelled_batch(): void
    {
        $this->seedProduct('CANCEL01');

        $batch = SeoGenerationBatch::create([
            'type'        => 'product',
            'status'      => 'cancelled',
            'total_items' => 1,
        ]);

        $job = new GenerateProductSeoJob('CANCEL01', false, $batch->id);
        $job->handle($this->seoService());

        $this->assertEquals(1, $batch->fresh()->skipped_count);
        $this->assertNull(ProductSeoOverride::find('CANCEL01'), 'Cancelled batch must not create SEO override');
    }

    public function test_blocking_warnings_saved_to_override(): void
    {
        $this->seedProduct('BLOCK01');

        $provider = new class implements SeoAiProvider {
            public function generateProductSeo(array $productData, ?\Closure $cancelCheck = null): array
            {
                return [
                    'seo_title'             => 'Test product title',
                    'meta_description'      => 'Test meta description long enough for validation',
                    'h1'                    => 'Test H1',
                    'editorial_description' => 'Test editorial description',
                    'primary_keyword'       => 'test keyword',
                    'secondary_keywords'    => [],
                    'search_intent'         => 'commercial',
                    'warnings'              => ['Противоречие: в названии 60×80 см, а в описании 80×60 см'],
                    'missing_information'   => [],
                ];
            }
            public function generateCategorySeo(array $categoryData, ?\Closure $cancelCheck = null): array { return []; }
        };

        (new SeoGenerationService($provider))->generateForSku('BLOCK01');

        $override = ProductSeoOverride::find('BLOCK01');
        $this->assertTrue((bool) $override->has_blocking_warnings);
        $this->assertNotEmpty($override->ai_warnings);
    }

    public function test_non_blocking_warnings_do_not_set_blocking_flag(): void
    {
        $this->seedProduct('NONBLOCK01');

        $provider = new class implements SeoAiProvider {
            public function generateProductSeo(array $productData, ?\Closure $cancelCheck = null): array
            {
                return [
                    'seo_title'             => 'Test title',
                    'meta_description'      => 'Test meta description long enough',
                    'h1'                    => 'Test H1',
                    'editorial_description' => 'Test description',
                    'primary_keyword'       => 'test',
                    'secondary_keywords'    => [],
                    'search_intent'         => 'commercial',
                    'warnings'              => ['Мало данных о характеристиках товара'],
                    'missing_information'   => ['Технические характеристики'],
                ];
            }
            public function generateCategorySeo(array $categoryData, ?\Closure $cancelCheck = null): array { return []; }
        };

        (new SeoGenerationService($provider))->generateForSku('NONBLOCK01');

        $override = ProductSeoOverride::find('NONBLOCK01');
        $this->assertFalse((bool) $override->has_blocking_warnings);
    }

    public function test_generate_for_page_saves_to_draft_not_live(): void
    {
        DB::table('seo_page_settings')->updateOrInsert(
            ['page_key' => 'home'],
            ['seo_title' => 'Old title', 'meta_description' => null, 'h1' => null,
             'intro_text' => null, 'created_at' => now(), 'updated_at' => now()]
        );

        $this->seoService()->generateForPage('home');

        $page = DB::table('seo_page_settings')->where('page_key', 'home')->first();
        // generateForPage writes to DRAFT columns, not live
        $this->assertNotEmpty($page->draft_seo_title);
        $this->assertEquals('Old title', $page->seo_title, 'Live seo_title must stay unchanged until publishPageDraft() is called');
    }

    public function test_generate_for_page_throws_for_unknown_key(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->seoService()->generateForPage('nonexistent-page');
    }

    public function test_reserved_within_10_minutes_counted(): void
    {
        DB::table('ai_usage_logs')->insert([
            'entity_type'   => 'product',
            'entity_id'     => 'RES10MIN',
            'provider'      => 'openai',
            'model'         => 'gpt-4o-mini',
            'input_tokens'  => 0,
            'output_tokens' => 0,
            'cost_usd'      => 0.005,
            'status'        => 'reserved',
            'created_at'    => now()->subMinutes(9),
        ]);

        $cost = AiUsageLog::todayCostUsd();
        $this->assertGreaterThan(0.0, $cost, 'Reservation < 10 min old must count toward budget');
    }

    // ─────────────────────────────────────────────────────────────────
    // NB-SEO-05.2 regression tests
    // ─────────────────────────────────────────────────────────────────

    public function test_publish_category_draft_copies_to_live_and_clears_draft(): void
    {
        DB::table('kaspi_categories')->insertOrIgnore([
            'id'        => '999902',
            'name'      => 'Категория публикации',
            'path'      => 'Тест / Категория публикации',
            'source_id' => 'src-999902',
        ]);

        $this->seoService()->generateForCategory('999902');

        $before = DB::table('kaspi_category_overrides')->where('category_id', '999902')->first();
        $this->assertNotEmpty($before->draft_seo_title, 'Draft must exist after generation');
        $this->assertNull($before->seo_title, 'Live must be NULL before publish');

        $this->seoService()->publishCategoryDraft('999902');

        $after = DB::table('kaspi_category_overrides')->where('category_id', '999902')->first();
        $this->assertNotEmpty($after->seo_title, 'Live seo_title must be populated after publish');
        $this->assertNull($after->draft_seo_title, 'Draft must be cleared after publish');
    }

    public function test_publish_page_draft_copies_to_live_and_clears_draft(): void
    {
        DB::table('seo_page_settings')->updateOrInsert(
            ['page_key' => 'about'],
            ['seo_title' => 'Old about title', 'meta_description' => null, 'h1' => null,
             'intro_text' => null, 'created_at' => now(), 'updated_at' => now()]
        );

        $this->seoService()->generateForPage('about');

        $before = DB::table('seo_page_settings')->where('page_key', 'about')->first();
        $this->assertNotEmpty($before->draft_seo_title, 'Draft must exist after generation');
        $this->assertEquals('Old about title', $before->seo_title, 'Live must stay unchanged before publish');

        $this->seoService()->publishPageDraft('about');

        $after = DB::table('seo_page_settings')->where('page_key', 'about')->first();
        $this->assertNotEmpty($after->seo_title, 'Live seo_title must be populated after publish');
        $this->assertNotEquals('Old about title', $after->seo_title, 'Live must reflect AI draft after publish');
        $this->assertNull($after->draft_seo_title, 'Draft must be cleared after publish');
    }

    public function test_batch_cancelled_mid_generation_propagates_as_skipped(): void
    {
        $this->seedProduct('MIDCANCEL01');

        $batch = SeoGenerationBatch::create([
            'type'        => 'product',
            'status'      => 'running',
            'total_items' => 1,
        ]);

        // Provider that simulates cancel check firing
        $provider = new class implements SeoAiProvider {
            public function generateProductSeo(array $productData, ?\Closure $cancelCheck = null): array
            {
                if ($cancelCheck && ($cancelCheck)()) {
                    throw new \App\Exceptions\BatchCancelledException('Batch отменён');
                }
                return [
                    'seo_title' => 'x', 'meta_description' => 'x', 'h1' => 'x',
                    'editorial_description' => 'x', 'primary_keyword' => 'x',
                    'secondary_keywords' => [], 'search_intent' => 'commercial',
                    'warnings' => [], 'missing_information' => [],
                ];
            }
            public function generateCategorySeo(array $categoryData, ?\Closure $cancelCheck = null): array { return []; }
        };

        // Cancel the batch so the check fires
        $batch->update(['status' => 'cancelled']);

        $job = new GenerateProductSeoJob('MIDCANCEL01', false, $batch->id);
        $job->handle(new SeoGenerationService($provider));

        // Job catches BatchCancelledException and increments skipped
        $this->assertEquals(1, $batch->fresh()->skipped_count);
        $this->assertNull(ProductSeoOverride::find('MIDCANCEL01'), 'No override created when cancelled');
    }

    public function test_auto_publish_enabled_publishes_non_blocking_override(): void
    {
        $this->seedProduct('AUTOPUB01');

        // Enable auto-publish in settings
        if (DB::getSchemaBuilder()->hasTable('seo_ai_settings')) {
            \App\Models\SeoAiSetting::current()->update(['auto_publish_on_success' => true]);
        }

        $provider = new class implements SeoAiProvider {
            public function generateProductSeo(array $productData, ?\Closure $cancelCheck = null): array
            {
                return [
                    'seo_title'             => 'Auto publish title',
                    'meta_description'      => 'Auto publish meta description long enough',
                    'h1'                    => 'Auto publish H1',
                    'editorial_description' => 'Auto publish description',
                    'primary_keyword'       => 'auto',
                    'secondary_keywords'    => [],
                    'search_intent'         => 'commercial',
                    'warnings'              => [],
                    'missing_information'   => [],
                ];
            }
            public function generateCategorySeo(array $categoryData, ?\Closure $cancelCheck = null): array { return []; }
        };

        $svc = new SeoGenerationService($provider);
        $svc->generateForSku('AUTOPUB01');

        $override = ProductSeoOverride::find('AUTOPUB01');
        $this->assertNotNull($override);
        $this->assertEquals('published', $override->status, 'Non-blocking SEO with auto-publish enabled should be published immediately');
    }

    public function test_auto_publish_does_not_publish_when_blocking_warnings(): void
    {
        $this->seedProduct('AUTOSKIP01');

        if (DB::getSchemaBuilder()->hasTable('seo_ai_settings')) {
            \App\Models\SeoAiSetting::current()->update(['auto_publish_on_success' => true]);
        }

        $provider = new class implements SeoAiProvider {
            public function generateProductSeo(array $productData, ?\Closure $cancelCheck = null): array
            {
                return [
                    'seo_title'             => 'Skip publish title',
                    'meta_description'      => 'Skip publish meta description long enough',
                    'h1'                    => 'Skip publish H1',
                    'editorial_description' => 'Skip publish description',
                    'primary_keyword'       => 'skip',
                    'secondary_keywords'    => [],
                    'search_intent'         => 'commercial',
                    'warnings'              => ['Противоречие: данные не совпадают'],
                    'missing_information'   => [],
                ];
            }
            public function generateCategorySeo(array $categoryData, ?\Closure $cancelCheck = null): array { return []; }
        };

        $svc = new SeoGenerationService($provider);
        $svc->generateForSku('AUTOSKIP01');

        $override = ProductSeoOverride::find('AUTOSKIP01');
        $this->assertNotNull($override);
        $this->assertNotEquals('published', $override->status, 'Blocking warnings must prevent auto-publish');
        $this->assertTrue((bool) $override->has_blocking_warnings);
    }

    public function test_queue_retry_after_config_default_is_420(): void
    {
        $this->assertEquals(420, config('queue.connections.database.retry_after'));
    }
}
