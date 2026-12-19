<?php

namespace Tests\Feature;

use App\Jobs\SubmitSitemapToGscJob;
use App\Models\GscSetting;
use App\Models\SitemapSubmissionLog;
use App\Services\Gsc\GscApiClient;
use App\Services\Gsc\GscAuthService;
use App\Services\Gsc\SitemapSubmissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SitemapSubmissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Bypass JWT building — tests don't need a real service-account key
        $this->mock(GscAuthService::class, function ($mock) {
            $mock->shouldReceive('getAccessToken')->andReturn('fake-access-token');
        });
    }

    private function createGscSetting(): GscSetting
    {
        return GscSetting::create([
            'site_url'              => 'https://net-bazar.kz/',
            'is_active'             => true,
            'service_account_email' => 'test@example.iam.gserviceaccount.com',
            'encrypted_key_json'    => encrypt('{"type":"service_account"}'),
        ]);
    }

    // ─── GscApiClient::submitSitemap ──────────────────────────────────

    public function test_gsc_api_client_submit_sitemap_success(): void
    {
        $setting = $this->createGscSetting();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*/sitemaps/*' => Http::response('', 204),
        ]);

        $client = app(GscApiClient::class);
        $result = $client->submitSitemap($setting, 'https://net-bazar.kz/sitemap.xml');

        $this->assertTrue($result);
    }

    public function test_gsc_api_client_submit_sitemap_throws_on_error(): void
    {
        $setting = $this->createGscSetting();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*/sitemaps/*'
                => Http::response(['error' => ['message' => 'Permission denied']], 403),
        ]);

        $client = app(GscApiClient::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Permission denied/');

        $client->submitSitemap($setting, 'https://net-bazar.kz/sitemap.xml');
    }

    // ─── SitemapSubmissionService ─────────────────────────────────────

    public function test_submission_service_records_success(): void
    {
        $this->createGscSetting();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*/sitemaps/*' => Http::response('', 204),
        ]);

        $service = app(SitemapSubmissionService::class);
        $log     = $service->submitIndex(false);

        $this->assertEquals('submitted', $log->status);
        $this->assertEquals(204, $log->http_code);
        $this->assertFalse($log->is_auto);
    }

    public function test_submission_service_records_failure(): void
    {
        $this->createGscSetting();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*/sitemaps/*'
                => Http::response(['error' => ['message' => 'Site not verified']], 403),
        ]);

        $service = app(SitemapSubmissionService::class);
        $log     = $service->submitIndex(false);

        $this->assertEquals('failed', $log->status);
        $this->assertStringContainsString('Site not verified', $log->response_message);
    }

    public function test_submission_service_fails_gracefully_without_gsc(): void
    {
        // No GSC setting — should return a failed log with a helpful message
        $service = app(SitemapSubmissionService::class);
        $log     = $service->submitIndex(false);

        $this->assertEquals('failed', $log->status);
        $this->assertStringContainsString('GSC не настроен', $log->response_message);
    }

    public function test_submission_service_records_auto_flag(): void
    {
        $this->createGscSetting();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*/sitemaps/*' => Http::response('', 204),
        ]);

        $service = app(SitemapSubmissionService::class);
        $log     = $service->submitIndex(true);

        $this->assertTrue($log->is_auto);
        $this->assertEquals('submitted', $log->status);
    }

    // ─── SubmitSitemapToGscJob ────────────────────────────────────────

    public function test_submit_sitemap_job_dispatches(): void
    {
        Queue::fake();
        SubmitSitemapToGscJob::dispatch(false);
        Queue::assertPushed(SubmitSitemapToGscJob::class);
    }

    public function test_submit_sitemap_job_unique_id_is_daily(): void
    {
        $job = new SubmitSitemapToGscJob(false);
        $this->assertEquals('sitemap-submit-' . today()->toDateString(), $job->uniqueId());
    }

    // ─── Log model ───────────────────────────────────────────────────

    public function test_sitemap_submission_log_creates(): void
    {
        SitemapSubmissionLog::create([
            'sitemap_url'      => 'https://net-bazar.kz/sitemap.xml',
            'status'           => 'submitted',
            'http_code'        => 204,
            'response_message' => 'OK',
            'is_auto'          => false,
            'submitted_at'     => now(),
        ]);

        $this->assertDatabaseHas('sitemap_submission_logs', [
            'sitemap_url' => 'https://net-bazar.kz/sitemap.xml',
            'status'      => 'submitted',
        ]);
    }
}
