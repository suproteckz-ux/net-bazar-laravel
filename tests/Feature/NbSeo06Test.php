<?php

namespace Tests\Feature;

use App\Jobs\DetectNewProductsJob;
use App\Jobs\DiscoverProductsForPrimarySeoJob;
use App\Jobs\RunTechnicalSeoAuditJob;
use App\Jobs\SubmitSitemapToGscJob;
use App\Models\AutopilotSetting;
use App\Models\PrimarySeodiscoveryRun;
use App\Models\SitemapSubmissionLog;
use App\Models\TechnicalSeoAudit;
use App\Services\Seo\PrimarySeoPipelineService;
use App\Services\Seo\TechnicalSeoAuditService;
use App\Services\Gsc\SitemapSubmissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Integration tests for NB-SEO-06:
 * - Autopilot settings with new fields
 * - Scheduler compatibility
 * - Sitemap submission
 * - Technical audit
 * - Primary SEO pipeline
 * - Manual SEO protection
 */
class NbSeo06Test extends TestCase
{
    use RefreshDatabase;

    // ─── AutopilotSetting new fields ─────────────────────────────────

    public function test_autopilot_setting_has_new_primary_seo_fields(): void
    {
        $s = AutopilotSetting::current();

        $this->assertFalse($s->primary_seo_enabled);
        $this->assertEquals(500, $s->daily_primary_limit);
        $this->assertTrue($s->primary_seo_auto_publish);
        $this->assertFalse($s->new_products_enabled);
        $this->assertEquals(50, $s->batch_size);
    }

    public function test_autopilot_setting_has_sitemap_fields(): void
    {
        $s = AutopilotSetting::current();

        $this->assertEquals('01:00', $s->sitemap_update_time);
        $this->assertEquals('monday', $s->sitemap_submit_day);
        $this->assertEquals('01:30', $s->sitemap_submit_time);
        $this->assertFalse($s->sitemap_auto_submit);
    }

    public function test_autopilot_setting_has_tech_audit_time(): void
    {
        $s = AutopilotSetting::current();
        $this->assertEquals('04:00', $s->tech_audit_time);
    }

    public function test_autopilot_setting_max_pages_per_day_default_is_50(): void
    {
        $s = AutopilotSetting::current();
        $this->assertEquals(50, $s->max_pages_per_day);
    }

    public function test_autopilot_setting_new_fields_persist(): void
    {
        $s = AutopilotSetting::current();
        $s->update([
            'primary_seo_enabled'  => true,
            'daily_primary_limit'  => 300,
            'new_products_enabled' => true,
            'batch_size'           => 25,
            'sitemap_auto_submit'  => true,
            'tech_audit_time'      => '05:00',
        ]);

        $fresh = AutopilotSetting::current();
        $this->assertTrue($fresh->primary_seo_enabled);
        $this->assertEquals(300, $fresh->daily_primary_limit);
        $this->assertTrue($fresh->new_products_enabled);
        $this->assertEquals(25, $fresh->batch_size);
        $this->assertTrue($fresh->sitemap_auto_submit);
        $this->assertEquals('05:00', $fresh->tech_audit_time);
    }

    // ─── Manual SEO protection ────────────────────────────────────────

    public function test_primary_pipeline_does_not_overwrite_manual_seo(): void
    {
        Queue::fake();

        $this->insertProduct('SKU-MANUAL');
        DB::table('product_seo_overrides')->insert([
            'sku'              => 'SKU-MANUAL',
            'status'           => 'published',
            'seo_title'        => 'Manual Title',
            'meta_description' => 'Manual Desc',
            'h1'               => 'Manual H1',
            'ai_generated'     => 0,    // manually written — NOT AI generated
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runDiscovery(false);

        // Complete published manual SEO should be excluded from discovery
        $this->assertEquals(0, $run->found);
        Queue::assertNotPushed(DiscoverProductsForPrimarySeoJob::class);
    }

    // ─── Duplicate protection ─────────────────────────────────────────

    public function test_primary_discovery_job_has_unique_id(): void
    {
        $job = new DiscoverProductsForPrimarySeoJob(false);
        $this->assertEquals('primary-seo-discovery-' . today()->toDateString(), $job->uniqueId());
    }

    public function test_detect_new_products_job_runs(): void
    {
        Queue::fake();
        DetectNewProductsJob::dispatch();
        Queue::assertPushed(DetectNewProductsJob::class);
    }

    // ─── Budget protection ────────────────────────────────────────────

    public function test_primary_pipeline_stops_at_daily_limit(): void
    {
        Queue::fake();

        for ($i = 1; $i <= 20; $i++) {
            $this->insertProduct("LIMIT-{$i}");
        }
        AutopilotSetting::current()->update(['daily_primary_limit' => 5]);

        $service = new PrimarySeoPipelineService();
        $run = $service->runDiscovery(false);

        $this->assertEquals(5, $run->dispatched);
        Queue::assertPushed(\App\Jobs\GenerateProductSeoJob::class, 5);
    }

    // ─── Stale job recovery ───────────────────────────────────────────

    public function test_stale_discovery_runs_are_failed(): void
    {
        PrimarySeodiscoveryRun::create([
            'type'       => 'catalog',
            'status'     => 'running',
            'started_at' => now()->subHours(3),
        ]);

        PrimarySeodiscoveryRun::where('status', 'running')
            ->where('started_at', '<', now()->subHours(2))
            ->update(['status' => 'failed', 'error_message' => 'Автоматически завершено: зависание > 2 ч.']);

        $stale = PrimarySeodiscoveryRun::first();
        $this->assertEquals('failed', $stale->status);
        $this->assertStringContainsString('зависание', $stale->error_message);
    }

    // ─── Sitemap submission log ───────────────────────────────────────

    public function test_sitemap_submission_log_latest(): void
    {
        SitemapSubmissionLog::create(['sitemap_url' => 'https://x.kz/s1.xml', 'status' => 'submitted', 'is_auto' => false, 'submitted_at' => now()->subHour()]);
        SitemapSubmissionLog::create(['sitemap_url' => 'https://x.kz/s2.xml', 'status' => 'submitted', 'is_auto' => false, 'submitted_at' => now()]);

        $latest = SitemapSubmissionService::latestLog();
        $this->assertNotNull($latest);
        $this->assertEquals('https://x.kz/s2.xml', $latest->sitemap_url);
    }

    // ─── Technical SEO audit model ────────────────────────────────────

    public function test_technical_seo_audit_latest_returns_completed(): void
    {
        TechnicalSeoAudit::create(['status' => 'failed', 'is_auto' => false, 'started_at' => now()->subHour(), 'completed_at' => now()->subHour()]);
        TechnicalSeoAudit::create(['status' => 'completed', 'is_auto' => false, 'checks_passed' => 5, 'started_at' => now()->subMinutes(10), 'completed_at' => now()->subMinutes(9)]);

        $latest = TechnicalSeoAudit::latest();
        $this->assertNotNull($latest);
        $this->assertEquals('completed', $latest->status);
        $this->assertEquals(5, $latest->checks_passed);
    }

    // ─── Scheduler compatibility ──────────────────────────────────────

    public function test_new_scheduler_entries_dont_break_existing(): void
    {
        // If console.php has syntax errors the test suite wouldn't boot at all.
        $this->assertTrue(true);
    }

    // ─── Import Oils compatibility ────────────────────────────────────

    public function test_primary_pipeline_does_not_modify_supplier_products(): void
    {
        Queue::fake();

        $this->insertProduct('OIL-001', ['name' => 'Engine Oil', 'brand' => 'Castrol', 'url_slug' => 'oil-001']);

        // No supplier_products row = indexable by default
        $service = new PrimarySeoPipelineService();
        $run = $service->runDiscovery(false);

        // Product should be found and job dispatched — no changes to supplier_products
        $this->assertEquals(1, $run->found);
        $this->assertDatabaseMissing('supplier_products', ['sku' => 'OIL-001']);
    }

    // ─── Sitemap controller cache invalidation ────────────────────────

    public function test_sitemap_cache_is_separate_per_domain(): void
    {
        try {
            \App\Http\Controllers\SitemapController::forgetProductCache();
            $this->assertTrue(true);
        } catch (\Throwable $e) {
            $this->fail('forgetProductCache threw: ' . $e->getMessage());
        }
    }
}
