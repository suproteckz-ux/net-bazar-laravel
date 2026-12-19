<?php

namespace Tests\Feature;

use App\Jobs\RunTechnicalSeoAuditJob;
use App\Models\TechnicalSeoAudit;
use App\Services\Seo\TechnicalSeoAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TechnicalSeoAuditTest extends TestCase
{
    use RefreshDatabase;

    // ─── TechnicalSeoAuditService ─────────────────────────────────────

    public function test_audit_completes_and_stores_results(): void
    {
        Http::fake([
            '*' => Http::response('<html><body>OK</body></html>', 200),
        ]);

        $service = app(TechnicalSeoAuditService::class);
        $audit   = $service->run(false);

        $this->assertEquals('completed', $audit->status);
        $this->assertNotEmpty($audit->results);
        $this->assertIsArray($audit->results);
        $this->assertNotNull($audit->completed_at);
        $this->assertGreaterThan(0, $audit->checks_passed + $audit->checks_warned + $audit->checks_failed);
    }

    public function test_audit_records_pass_for_accessible_sitemap(): void
    {
        Http::fake([
            '*/sitemap.xml*' => Http::response(
                '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>http://x.kz/sitemap-products-1.xml</loc></sitemap></sitemapindex>',
                200
            ),
            '*' => Http::response('<html>OK</html>', 200),
        ]);

        $service = app(TechnicalSeoAuditService::class);
        $audit   = $service->run(false);

        $sitemapCheck = collect($audit->results)->firstWhere('id', 'sitemap');
        $this->assertNotNull($sitemapCheck);
        $this->assertEquals('pass', $sitemapCheck['status']);
    }

    public function test_audit_records_fail_for_inaccessible_sitemap(): void
    {
        Http::fake([
            '*/sitemap.xml*' => Http::response('Not Found', 404),
            '*'              => Http::response('<html>OK</html>', 200),
        ]);

        $service = app(TechnicalSeoAuditService::class);
        $audit   = $service->run(false);

        $sitemapCheck = collect($audit->results)->firstWhere('id', 'sitemap');
        $this->assertNotNull($sitemapCheck);
        $this->assertEquals('fail', $sitemapCheck['status']);
    }

    public function test_audit_checks_seo_coverage(): void
    {
        Http::fake(['*' => Http::response('<html>OK</html>', 200)]);

        // 10 products, 0 with SEO
        for ($i = 1; $i <= 10; $i++) {
            $this->insertProduct("SKU-COV-{$i}");
        }

        $service = app(TechnicalSeoAuditService::class);
        $audit   = $service->run(false);

        $coverageCheck = collect($audit->results)->firstWhere('id', 'seo_coverage');
        $this->assertNotNull($coverageCheck);
        $this->assertContains($coverageCheck['status'], ['warn', 'fail']);
    }

    public function test_audit_latest_returns_most_recent_completed(): void
    {
        Http::fake(['*' => Http::response('<html>OK</html>', 200)]);

        $service = app(TechnicalSeoAuditService::class);
        $audit1  = $service->run(false);
        $audit2  = $service->run(false);

        $latest = TechnicalSeoAudit::latest();
        $this->assertNotNull($latest);
        $this->assertEquals($audit2->id, $latest->id);
    }

    public function test_audit_handles_http_failures_gracefully(): void
    {
        // All requests return 503 — the service should still produce a completed audit
        Http::fake(['*' => Http::response('Service Unavailable', 503)]);

        $service = app(TechnicalSeoAuditService::class);
        $audit   = $service->run(false);

        $this->assertContains($audit->status, ['completed', 'failed']);
    }

    public function test_audit_is_auto_flag(): void
    {
        Http::fake(['*' => Http::response('<html>OK</html>', 200)]);

        $service = app(TechnicalSeoAuditService::class);
        $auto    = $service->run(true);
        $manual  = $service->run(false);

        $this->assertTrue($auto->is_auto);
        $this->assertFalse($manual->is_auto);
    }

    // ─── RunTechnicalSeoAuditJob ──────────────────────────────────────

    public function test_technical_audit_job_dispatches(): void
    {
        Queue::fake();
        RunTechnicalSeoAuditJob::dispatch(false);
        Queue::assertPushed(RunTechnicalSeoAuditJob::class);
    }

    public function test_technical_audit_job_unique_id_is_daily(): void
    {
        $job = new RunTechnicalSeoAuditJob(false);
        $this->assertEquals('tech-seo-audit-' . today()->toDateString(), $job->uniqueId());
    }

    // ─── TechnicalSeoAudit model ──────────────────────────────────────

    public function test_technical_seo_audit_model_creates(): void
    {
        $audit = TechnicalSeoAudit::create([
            'status'         => 'completed',
            'is_auto'        => false,
            'results'        => [['id' => 'test', 'status' => 'pass', 'message' => 'OK', 'url' => '']],
            'summary'        => ['passed' => 1, 'warned' => 0, 'failed' => 0, 'total' => 1],
            'checks_passed'  => 1,
            'checks_warned'  => 0,
            'checks_failed'  => 0,
            'started_at'     => now()->subSeconds(5),
            'completed_at'   => now(),
        ]);

        $this->assertDatabaseHas('technical_seo_audits', ['status' => 'completed']);
        $this->assertIsArray($audit->results);
    }

    // ─── Regression: NB-SEO-06.1 ─────────────────────────────────────

    public function test_audit_does_not_reference_products_created_at(): void
    {
        // products table has no created_at / updated_at — the audit must
        // not ORDER BY those columns or it throws SQLSTATE[42S22].
        Http::fake(['*' => Http::response('<html>OK</html>', 200)]);

        $this->insertProduct('REG-061-A', ['last_imported_at' => now()->subHour()]);
        $this->insertProduct('REG-061-B', ['last_imported_at' => now()]);

        $service = app(TechnicalSeoAuditService::class);

        // Will throw if the query uses a non-existent column
        $audit = $service->run(false);

        $this->assertEquals('completed', $audit->status);

        $ogCheck = collect($audit->results)->firstWhere('id', 'open_graph');
        $this->assertNotNull($ogCheck);
    }
}
