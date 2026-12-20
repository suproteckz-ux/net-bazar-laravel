<?php

namespace Tests\Feature;

use App\Jobs\GenerateManualCategorySeoJob;
use App\Models\AutopilotSetting;
use App\Models\ManualCategory;
use App\Models\PrimarySeodiscoveryRun;
use App\Services\Seo\PrimarySeoPipelineService;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Integration tests for NB-SEO-07: manual category SEO workflow.
 */
class ManualCategorySeoTest extends TestCase
{
    use RefreshDatabase;

    private function makeCategory(array $overrides = []): ManualCategory
    {
        return ManualCategory::create(array_merge([
            'name'       => 'Тестовая категория ' . uniqid(),
            'slug'       => 'test-cat-' . uniqid(),
            'is_active'  => true,
            'sort_order' => 0,
            'seo_status' => 'none',
        ], $overrides));
    }

    private function seedAutopilotSettings(): void
    {
        DB::table('autopilot_settings')->insertOrIgnore([
            'id'                  => 1,
            'is_enabled'          => false,
            'daily_primary_limit' => 50,
            'batch_size'          => 10,
            'run_time'            => '03:00',
            'baseline_date'       => null,
            'baseline_stats'      => null,
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);
    }

    public function test_autopilot_discovers_grandchild_and_publishes_ready_draft(): void
    {
        Queue::fake();
        $this->seedAutopilotSettings();
        \App\Models\SeoAiSetting::current()->update(['auto_publish_categories_on_success'=>true]);
        $root=$this->makeCategory(['draft_seo_title'=>'Title','draft_meta_description'=>'Description','draft_h1'=>'Heading','draft_seo_text'=>'Text']);
        $mid=$this->makeCategory(['parent_id'=>$root->id]);
        $leaf=$this->makeCategory(['parent_id'=>$mid->id]);
        $this->insertProduct('TEST-TREE');
        DB::table('product_manual_categories')->insert(['manual_category_id'=>$leaf->id,'sku'=>'TEST-TREE','sort_order'=>0]);
        $run=app(PrimarySeoPipelineService::class)->runManualCategoryDiscovery(true);
        $this->assertSame('published',$root->refresh()->seo_status);
        $this->assertSame('Title',$root->seo_title);
        $this->assertSame(2,$run->dispatched);
        Queue::assertPushed(GenerateManualCategorySeoJob::class,2);
        $this->assertDatabaseCount('ai_usage_logs',0);
    }

    public function test_autopilot_category_switches_persist(): void
    {
        $this->actingAs(\App\Models\User::factory()->create());
        \Livewire\Livewire::test(\App\Filament\Pages\SeoAutopilot::class)
            ->set('manual_cat_seo_enabled',true)->set('kaspi_cat_seo_enabled',true)->call('save')->assertHasNoErrors();
        $this->assertDatabaseHas('autopilot_settings',['manual_cat_seo_enabled'=>1,'kaspi_cat_seo_enabled'=>1]);
    }

    // --- ManualCategory model helpers ---

    public function test_has_draft_returns_true_when_draft_seo_title_set(): void
    {
        $cat = $this->makeCategory(['draft_seo_title' => 'AI черновик title']);
        $this->assertTrue($cat->hasDraft());
    }

    public function test_has_draft_returns_false_when_no_draft(): void
    {
        $cat = $this->makeCategory();
        $this->assertFalse($cat->hasDraft());
    }

    public function test_is_fully_seo_published_true_when_all_fields_set(): void
    {
        $cat = $this->makeCategory([
            'seo_status'      => 'published',
            'seo_title'       => 'Title',
            'seo_description' => 'Description',
            'h1'              => 'H1',
        ]);
        $this->assertTrue($cat->isFullySeoPublished());
    }

    public function test_is_fully_seo_published_false_when_missing_fields(): void
    {
        $cat = $this->makeCategory([
            'seo_status' => 'published',
            'seo_title'  => 'Title',
        ]);
        $this->assertFalse($cat->isFullySeoPublished());
    }

    public function test_is_fully_seo_published_false_when_status_not_published(): void
    {
        $cat = $this->makeCategory([
            'seo_status'      => 'draft',
            'seo_title'       => 'Title',
            'seo_description' => 'Desc',
            'h1'              => 'H1',
        ]);
        $this->assertFalse($cat->isFullySeoPublished());
    }

    // --- SeoGenerationService::generateForManualCategory() ---

    public function test_generate_for_manual_category_writes_draft(): void
    {
        $cat = $this->makeCategory();

        $seoGen = $this->app->make(SeoGenerationService::class);
        $result = $seoGen->generateForManualCategory($cat->id);

        $this->assertInstanceOf(ManualCategory::class, $result);
        $fresh = $cat->fresh();
        $this->assertNotEmpty($fresh->draft_seo_title);
        $this->assertNotEmpty($fresh->draft_meta_description);
        $this->assertNotEmpty($fresh->draft_h1);
        $this->assertTrue((bool) $fresh->seo_ai_generated);
        $this->assertSame('draft', $fresh->seo_status);
    }

    public function test_generate_for_manual_category_skips_when_fully_published_and_no_overwrite(): void
    {
        $cat = $this->makeCategory([
            'seo_status'      => 'published',
            'seo_title'       => 'Existing Title',
            'seo_description' => 'Existing Desc',
            'h1'              => 'Existing H1',
        ]);

        $seoGen = $this->app->make(SeoGenerationService::class);
        $result = $seoGen->generateForManualCategory($cat->id, false);

        $fresh = $cat->fresh();
        $this->assertEmpty($fresh->draft_seo_title);
        $this->assertSame('published', $fresh->seo_status);
        $this->assertSame('Existing Title', $fresh->seo_title);
    }

    public function test_generate_for_manual_category_overwrites_when_flag_set(): void
    {
        $cat = $this->makeCategory([
            'seo_status'      => 'published',
            'seo_title'       => 'Existing Title',
            'seo_description' => 'Existing Desc',
            'h1'              => 'Existing H1',
        ]);

        $seoGen = $this->app->make(SeoGenerationService::class);
        $seoGen->generateForManualCategory($cat->id, true);

        $fresh = $cat->fresh();
        $this->assertNotEmpty($fresh->draft_seo_title);
    }

    // --- SeoGenerationService::publishManualCategoryDraft() ---

    public function test_publish_manual_category_draft_copies_to_live_fields(): void
    {
        $cat = $this->makeCategory([
            'draft_seo_title'       => 'Draft Title',
            'draft_meta_description'=> 'Draft Desc',
            'draft_h1'              => 'Draft H1',
            'draft_seo_text'        => 'Draft text body',
            'seo_status'            => 'draft',
            'seo_ai_generated'      => true,
        ]);

        $seoGen = $this->app->make(SeoGenerationService::class);
        $seoGen->publishManualCategoryDraft($cat->id);

        $fresh = $cat->fresh();
        $this->assertSame('Draft Title', $fresh->seo_title);
        $this->assertSame('Draft Desc', $fresh->seo_description);
        $this->assertSame('Draft H1', $fresh->h1);
        $this->assertSame('Draft text body', $fresh->description);
        $this->assertSame('published', $fresh->seo_status);
        // Draft columns cleared
        $this->assertEmpty($fresh->draft_seo_title);
        $this->assertEmpty($fresh->draft_meta_description);
        $this->assertEmpty($fresh->draft_h1);
        $this->assertEmpty($fresh->draft_seo_text);
    }

    // --- GenerateManualCategorySeoJob ---

    public function test_job_has_unique_id_per_category(): void
    {
        $jobA = new GenerateManualCategorySeoJob(1);
        $jobB = new GenerateManualCategorySeoJob(2);
        $jobC = new GenerateManualCategorySeoJob(1);

        $this->assertSame('seo-manual-cat-1', $jobA->uniqueId());
        $this->assertSame('seo-manual-cat-2', $jobB->uniqueId());
        $this->assertSame($jobA->uniqueId(), $jobC->uniqueId());
    }

    public function test_job_dispatches_to_queue(): void
    {
        Queue::fake();
        $cat = $this->makeCategory();

        GenerateManualCategorySeoJob::dispatch($cat->id, false)->onQueue('default');

        Queue::assertPushed(GenerateManualCategorySeoJob::class, fn ($job) =>
            $job->categoryId === $cat->id && $job->overwritePublished === false
        );
    }

    // --- PrimarySeoPipelineService::runManualCategoryDiscovery() ---

    public function test_discovery_finds_active_categories_without_seo(): void
    {
        $this->seedAutopilotSettings();
        Queue::fake();

        $cat1 = $this->makeCategory(['seo_status' => 'none']);
        $cat2 = $this->makeCategory(['seo_status' => 'none']);
        $cat3 = $this->makeCategory([
            'seo_status'      => 'published',
            'seo_title'       => 'Title',
            'seo_description' => 'Desc',
            'h1'              => 'H1',
        ]);

        // Add a product to each category so they pass the non-empty filter
        foreach ([$cat1, $cat2, $cat3] as $i => $cat) {
            $sku = 'MC-TEST-' . $cat->id;
            $this->insertProduct($sku);
            DB::table('product_manual_categories')->insert([
                'manual_category_id' => $cat->id,
                'sku'                => $sku,
                'sort_order'         => 0,
            ]);
        }

        $service = new PrimarySeoPipelineService();
        $run = $service->runManualCategoryDiscovery(false);

        $this->assertSame('completed', $run->status);
        $this->assertSame(2, $run->found);
        $this->assertSame(2, $run->dispatched);

        Queue::assertPushed(GenerateManualCategorySeoJob::class, 2);
    }

    public function test_discovery_skips_empty_categories(): void
    {
        $this->seedAutopilotSettings();
        Queue::fake();

        // Category with no products
        $emptycat = $this->makeCategory(['seo_status' => 'none']);
        // Category with a product
        $filledcat = $this->makeCategory(['seo_status' => 'none']);
        $sku = 'MC-FILLED-' . $filledcat->id;
        $this->insertProduct($sku);
        DB::table('product_manual_categories')->insert([
            'manual_category_id' => $filledcat->id,
            'sku'                => $sku,
            'sort_order'         => 0,
        ]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runManualCategoryDiscovery(false);

        $this->assertSame(1, $run->dispatched);
        Queue::assertPushed(GenerateManualCategorySeoJob::class, fn ($job) =>
            $job->categoryId === $filledcat->id
        );
    }

    public function test_discovery_respects_daily_limit(): void
    {
        $this->seedAutopilotSettings();
        // Set a very low limit
        DB::table('autopilot_settings')->where('id', 1)->update(['daily_primary_limit' => 1]);
        Queue::fake();

        for ($i = 0; $i < 3; $i++) {
            $cat = $this->makeCategory(['seo_status' => 'none']);
            $sku = 'MC-LIMIT-' . $cat->id;
            $this->insertProduct($sku);
            DB::table('product_manual_categories')->insert([
                'manual_category_id' => $cat->id,
                'sku'                => $sku,
                'sort_order'         => 0,
            ]);
        }

        $service = new PrimarySeoPipelineService();
        $run = $service->runManualCategoryDiscovery(false);

        $this->assertSame(1, $run->dispatched);
        Queue::assertPushed(GenerateManualCategorySeoJob::class, 1);
    }

    public function test_discovery_ignores_inactive_categories(): void
    {
        $this->seedAutopilotSettings();
        Queue::fake();

        $inactive = $this->makeCategory(['is_active' => false, 'seo_status' => 'none']);
        $sku = 'MC-INACT-' . $inactive->id;
        $this->insertProduct($sku);
        DB::table('product_manual_categories')->insert([
            'manual_category_id' => $inactive->id,
            'sku'                => $sku,
            'sort_order'         => 0,
        ]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runManualCategoryDiscovery(false);

        $this->assertSame(0, $run->dispatched);
    }

    public function test_discovery_creates_discovery_run_record(): void
    {
        $this->seedAutopilotSettings();
        Queue::fake();

        $service = new PrimarySeoPipelineService();
        $run = $service->runManualCategoryDiscovery(false);

        $this->assertInstanceOf(PrimarySeodiscoveryRun::class, $run);
        $this->assertSame('manual_categories', $run->type);
        $this->assertSame('completed', $run->status);
    }

    // ─── BUG-01 regression (NB-SEO-08) ───────────────────────────────

    /**
     * 'manual_category_pipeline' is 24 chars; the original varchar(20) caused
     * SQLSTATE[22001] truncation, silently failing all batch creation and
     * returning a run with null found/dispatched.
     */
    public function test_discovery_creates_batch_with_full_type_name(): void
    {
        $this->seedAutopilotSettings();
        Queue::fake();

        $cat = $this->makeCategory(['seo_status' => 'none']);
        $sku = 'BUG01-' . $cat->id;
        $this->insertProduct($sku);
        DB::table('product_manual_categories')->insert([
            'manual_category_id' => $cat->id,
            'sku'                => $sku,
            'sort_order'         => 0,
        ]);

        $service = new PrimarySeoPipelineService();
        $run     = $service->runManualCategoryDiscovery(false);

        // Run must succeed (no truncation exception)
        $this->assertSame('completed', $run->status,
            'Run failed — possible varchar truncation on batch type column');
        $this->assertSame(1, $run->found);
        $this->assertSame(1, $run->dispatched);

        $batch = \App\Models\SeoGenerationBatch::where('type', 'manual_category_pipeline')->first();
        $this->assertNotNull($batch, 'Batch with type manual_category_pipeline must be created');
    }

    /**
     * The batch total_items must equal the number of jobs actually dispatched,
     * not the daily capacity ceiling (BUG-02 / NB-SEO-08).
     */
    public function test_discovery_batch_total_items_equals_dispatched_not_limit(): void
    {
        $this->seedAutopilotSettings();
        // Limit is 50 but only 2 categories exist
        DB::table('autopilot_settings')->where('id', 1)->update(['daily_primary_limit' => 50]);
        Queue::fake();

        for ($i = 0; $i < 2; $i++) {
            $cat = $this->makeCategory(['seo_status' => 'none']);
            $sku = 'TOT-' . $cat->id;
            $this->insertProduct($sku);
            DB::table('product_manual_categories')->insert([
                'manual_category_id' => $cat->id,
                'sku'                => $sku,
                'sort_order'         => 0,
            ]);
        }

        $service = new PrimarySeoPipelineService();
        $service->runManualCategoryDiscovery(false);

        $batch = \App\Models\SeoGenerationBatch::where('type', 'manual_category_pipeline')
            ->latest()->first();
        $this->assertNotNull($batch);
        $this->assertSame(2, $batch->total_items,
            'total_items must be 2 (actual dispatched), not 50 (limit)');
        $this->assertNull($batch->pilot_limit,
            'pilot_limit must be null for auto runs');
    }

    /**
     * When found < limit, the batch must eventually reach 'completed',
     * not stay at 'running' forever (BUG-02).
     */
    public function test_discovery_batch_completes_when_found_less_than_limit(): void
    {
        $this->seedAutopilotSettings();
        DB::table('autopilot_settings')->where('id', 1)->update(['daily_primary_limit' => 100]);
        Queue::fake();

        $cat = $this->makeCategory(['seo_status' => 'none']);
        $sku = 'LESS-' . $cat->id;
        $this->insertProduct($sku);
        DB::table('product_manual_categories')->insert([
            'manual_category_id' => $cat->id,
            'sku'                => $sku,
            'sort_order'         => 0,
        ]);

        $service = new PrimarySeoPipelineService();
        $service->runManualCategoryDiscovery(false);

        $batch = \App\Models\SeoGenerationBatch::where('type', 'manual_category_pipeline')
            ->latest()->first();
        $this->assertNotNull($batch);
        $this->assertSame(1, $batch->total_items);

        // Simulate the single job completing
        $batch->incrementSuccess();

        $this->assertSame('completed', $batch->fresh()->status,
            'Batch must complete when the only job succeeds');
    }
}
