<?php

namespace Tests\Feature;

use App\Jobs\DiscoverProductsForPrimarySeoJob;
use App\Jobs\GenerateProductSeoJob;
use App\Models\AutopilotSetting;
use App\Models\PrimarySeodiscoveryRun;
use App\Services\Seo\PrimarySeoPipelineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PrimarySeoPipelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AutopilotSetting::current();
    }

    // ─── runDiscovery ─────────────────────────────────────────────────

    public function test_empty_automatic_run_completes_without_batch(): void
    {
        Queue::fake();
        $run = (new PrimarySeoPipelineService())->runDiscovery(true);
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertEquals(0, $run->dispatched);
        Queue::assertNothingPushed();
    }

    public function test_shared_discovery_limit_and_duplicate_dispatch(): void
    {
        Queue::fake();
        AutopilotSetting::current()->update(['daily_primary_limit'=>1]);
        $this->insertProduct('NEW',['last_imported_at'=>now()]);
        $pipeline = new PrimarySeoPipelineService();
        $this->assertSame(1,$pipeline->runNewProductDetection()->dispatched);
        $this->assertFalse(GenerateProductSeoJob::enqueue('NEW',false));
        $this->assertSame(0,$pipeline->runDiscovery()->dispatched);
        Queue::assertPushed(GenerateProductSeoJob::class,1);
    }

    public function test_discovery_finds_products_without_seo(): void
    {
        Queue::fake();

        $this->insertProduct('SKU-A');
        $this->insertProduct('SKU-B');
        $this->insertProduct('SKU-C');

        $service = new PrimarySeoPipelineService();
        $run = $service->runDiscovery(false);

        $this->assertEquals('completed', $run->status);
        $this->assertEquals(3, $run->found);
        $this->assertEquals(3, $run->dispatched);
        Queue::assertPushed(GenerateProductSeoJob::class, 3);
    }

    public function test_discovery_skips_products_with_complete_published_seo(): void
    {
        Queue::fake();

        $this->insertProduct('SKU-FULL');
        $this->insertProduct('SKU-NONE');

        // Complete published SEO for SKU-FULL
        DB::table('product_seo_overrides')->insert([
            'sku'              => 'SKU-FULL',
            'status'           => 'published',
            'seo_title'        => 'Title',
            'meta_description' => 'Description',
            'h1'               => 'H1',
            'ai_generated'     => 1,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runDiscovery(false);

        $this->assertEquals('completed', $run->status);
        $this->assertEquals(1, $run->found);    // only SKU-NONE
        $this->assertEquals(1, $run->dispatched);
        Queue::assertPushed(GenerateProductSeoJob::class, 1);
    }

    public function test_discovery_includes_draft_seo_products(): void
    {
        Queue::fake();

        $this->insertProduct('SKU-DRAFT');

        DB::table('product_seo_overrides')->insert([
            'sku'              => 'SKU-DRAFT',
            'status'           => 'draft',
            'seo_title'        => 'Draft Title',
            'meta_description' => null,
            'h1'               => null,
            'ai_generated'     => 1,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runDiscovery(false);

        $this->assertEquals(1, $run->found);
        Queue::assertPushed(GenerateProductSeoJob::class, 1);
    }

    public function test_discovery_includes_incomplete_published_seo(): void
    {
        Queue::fake();

        $this->insertProduct('SKU-INCOMPLETE');

        DB::table('product_seo_overrides')->insert([
            'sku'              => 'SKU-INCOMPLETE',
            'status'           => 'published',
            'seo_title'        => 'Title',
            'meta_description' => '',      // missing
            'h1'               => null,    // missing
            'ai_generated'     => 1,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runDiscovery(false);

        $this->assertEquals(1, $run->found);
        Queue::assertPushed(GenerateProductSeoJob::class, 1);
    }

    public function test_discovery_respects_daily_limit(): void
    {
        Queue::fake();

        for ($i = 1; $i <= 10; $i++) {
            $this->insertProduct("SKU-LIM-{$i}");
        }

        AutopilotSetting::current()->update(['daily_primary_limit' => 3]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runDiscovery(false);

        $this->assertEquals(3, $run->dispatched);
        Queue::assertPushed(GenerateProductSeoJob::class, 3);
    }

    public function test_discovery_skips_products_without_url_slug(): void
    {
        Queue::fake();

        $this->insertProduct('SKU-NO-SLUG', ['url_slug' => null]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runDiscovery(false);

        $this->assertEquals(0, $run->found);
        Queue::assertNotPushed(GenerateProductSeoJob::class);
    }

    public function test_discovery_skips_supplier_non_indexable(): void
    {
        Queue::fake();

        $this->insertProduct('SKU-HIDDEN');
        DB::table('supplier_products')->insert([
            'supplier_code'       => 'TEST',
            'external_product_id' => 'ext-SKU-HIDDEN',
            'sku'                 => 'SKU-HIDDEN',
            'article'             => 'SKU-HIDDEN',
            'normalized_article'  => 'sku-hidden',
            'description'         => '',
            'attributes'          => '{}',
            'media'               => '[]',
            'observed_at'         => now()->toIso8601String(),
            'indexable'           => false,
            'revision'            => 1,
        ]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runDiscovery(false);

        $this->assertEquals(0, $run->found);
        Queue::assertNotPushed(GenerateProductSeoJob::class);
    }

    public function test_discovery_does_not_overwrite_manual_non_ai_seo(): void
    {
        Queue::fake();

        $this->insertProduct('SKU-MANUAL');
        DB::table('product_seo_overrides')->insert([
            'sku'              => 'SKU-MANUAL',
            'status'           => 'published',
            'seo_title'        => 'Manual Title',
            'meta_description' => 'Manual Desc',
            'h1'               => 'Manual H1',
            'ai_generated'     => 0,     // manually written
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runDiscovery(false);

        // Complete published SEO (even manual) is excluded
        $this->assertEquals(0, $run->found);
        Queue::assertNotPushed(GenerateProductSeoJob::class);
    }

    // ─── runNewProductDetection ───────────────────────────────────────

    public function test_new_product_detection_finds_recently_imported(): void
    {
        Queue::fake();

        $this->insertProduct('SKU-NEW', ['last_imported_at' => now()->subMinutes(30)]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runNewProductDetection();

        $this->assertEquals('completed', $run->status);
        $this->assertEquals(1, $run->found);
        $this->assertEquals(1, $run->dispatched);
        Queue::assertPushed(GenerateProductSeoJob::class);
    }

    public function test_new_product_detection_ignores_old_imports(): void
    {
        Queue::fake();

        $this->insertProduct('SKU-OLD', ['last_imported_at' => now()->subHours(3)]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runNewProductDetection();

        $this->assertEquals(0, $run->found);
        Queue::assertNotPushed(GenerateProductSeoJob::class);
    }

    public function test_new_product_detection_ignores_products_with_existing_seo(): void
    {
        Queue::fake();

        $this->insertProduct('SKU-HAS-SEO', ['last_imported_at' => now()->subMinutes(20)]);
        DB::table('product_seo_overrides')->insert([
            'sku' => 'SKU-HAS-SEO', 'status' => 'published',
            'seo_title' => 'T', 'meta_description' => 'D', 'h1' => 'H',
            'ai_generated' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runNewProductDetection();

        $this->assertEquals(0, $run->found);
        Queue::assertNotPushed(GenerateProductSeoJob::class);
    }

    // ─── Tracking and idempotency ─────────────────────────────────────

    public function test_discovery_run_is_recorded(): void
    {
        $count = PrimarySeodiscoveryRun::count();

        $service = new PrimarySeoPipelineService();
        $service->runDiscovery(false);

        $this->assertEquals($count + 1, PrimarySeodiscoveryRun::count());
    }

    public function test_discovery_daily_limit_respects_prior_runs(): void
    {
        Queue::fake();

        $this->insertProduct('SKU-P1');
        $this->insertProduct('SKU-P2');

        AutopilotSetting::current()->update(['daily_primary_limit' => 2]);

        // Simulate a prior run that already dispatched 2 today
        PrimarySeodiscoveryRun::create([
            'type'       => 'catalog',
            'status'     => 'completed',
            'dispatched' => 2,
            'started_at' => now(),
        ]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runDiscovery(false);

        // Daily limit already exhausted
        $this->assertEquals(0, $run->dispatched);
        $this->assertStringContainsString('лимит', mb_strtolower($run->metadata['skip_reason'] ?? ''));
    }

    public function test_discover_job_has_unique_id(): void
    {
        $job = new DiscoverProductsForPrimarySeoJob(false);
        $this->assertEquals('primary-seo-discovery-' . today()->toDateString(), $job->uniqueId());
    }

    // ─── BUG-02 regression (NB-SEO-08) ───────────────────────────────

    /**
     * createBatch() used to set total_items = $remaining (capacity).
     * When candidates < limit the batch stayed 'running' forever.
     */
    public function test_discovery_batch_total_items_equals_actual_dispatched(): void
    {
        Queue::fake();
        AutopilotSetting::current()->update(['daily_primary_limit' => 500]);

        // Insert only 2 products into an empty catalog
        $this->insertProduct('SKU-BATCH-A');
        $this->insertProduct('SKU-BATCH-B');

        $service = new PrimarySeoPipelineService();
        $service->runDiscovery(false);

        $batch = \App\Models\SeoGenerationBatch::where('type', 'primary_pipeline')->latest()->first();
        $this->assertNotNull($batch);
        $this->assertSame(2, $batch->total_items,
            'total_items must equal actual dispatched (2), not the daily limit (500)');
        $this->assertNull($batch->pilot_limit,
            'Auto-run batches must have null pilot_limit');
    }

    public function test_discovery_creates_no_batch_when_no_candidates(): void
    {
        Queue::fake();

        $service = new PrimarySeoPipelineService();
        $service->runDiscovery(false);

        $this->assertSame(0, \App\Models\SeoGenerationBatch::count(),
            'No batch must be created when there are no candidates');
    }

    public function test_discovery_batch_completes_when_all_jobs_succeed(): void
    {
        Queue::fake();
        $this->insertProduct('SKU-COMP-A');
        $this->insertProduct('SKU-COMP-B');

        $service = new PrimarySeoPipelineService();
        $service->runDiscovery(false);

        $batch = \App\Models\SeoGenerationBatch::where('type', 'primary_pipeline')->latest()->first();
        $this->assertNotNull($batch);

        $batch->incrementSuccess();
        $batch->incrementSuccess();

        $this->assertSame('completed', $batch->fresh()->status,
            'Batch must complete (not pause) when all items succeed');
    }
}
