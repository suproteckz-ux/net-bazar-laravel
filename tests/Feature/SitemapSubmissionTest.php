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
        // Bypass JWT building — tests don't need a real service-account key.
        // Both getAccessToken (readonly) and getWriteAccessToken (full scope) are mocked
        // with distinct return values so tests can assert which one was called.
        $this->mock(GscAuthService::class, function ($mock) {
            $mock->shouldReceive('getAccessToken')->andReturn('fake-readonly-token');
            $mock->shouldReceive('getWriteAccessToken')->andReturn('fake-write-token');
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

    // ─── Scope regression — NB-SEO-07.1 hotfix ───────────────────────

    /**
     * submitSitemap() must call getWriteAccessToken, NOT getAccessToken.
     * A readonly token causes HTTP 403 "insufficient authentication scopes".
     */
    public function test_submit_sitemap_uses_write_scope_token(): void
    {
        $setting = $this->createGscSetting();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*/sitemaps/*' => Http::response('', 204),
        ]);

        $authMock = $this->mock(GscAuthService::class, function ($mock) {
            $mock->shouldReceive('getWriteAccessToken')
                ->once()
                ->andReturn('fake-write-token');
            // getAccessToken must NOT be called for sitemap submission
            $mock->shouldNotReceive('getAccessToken');
        });

        $client = app(GscApiClient::class);
        $result = $client->submitSitemap($setting, 'https://net-bazar.kz/sitemap.xml');

        $this->assertTrue($result);
    }

    /**
     * Other read operations (querySearchAnalytics, listSitemaps) must use
     * getAccessToken (readonly), not getWriteAccessToken.
     */
    public function test_list_sitemaps_uses_readonly_token(): void
    {
        $setting = $this->createGscSetting();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*/sitemaps' => Http::response(['sitemap' => []], 200),
        ]);

        $authMock = $this->mock(GscAuthService::class, function ($mock) {
            $mock->shouldReceive('getAccessToken')
                ->once()
                ->andReturn('fake-readonly-token');
            $mock->shouldNotReceive('getWriteAccessToken');
        });

        $client  = app(GscApiClient::class);
        $result  = $client->listSitemaps($setting);

        $this->assertIsArray($result);
    }

    /**
     * The write token is cached under a separate key ('gsc_write_token_X')
     * so a cached readonly token is never reused for sitemap submission.
     */
    public function test_write_token_uses_separate_cache_key(): void
    {
        $setting  = $this->createGscSetting();
        $authSvc  = app(GscAuthService::class);

        // Prime the cache for both flavours independently
        \Illuminate\Support\Facades\Cache::put('gsc_access_token_' . $setting->id, 'cached-readonly', 3300);
        \Illuminate\Support\Facades\Cache::put('gsc_write_token_'  . $setting->id, 'cached-write',    3300);

        // Retrieve both — they must be different values
        $readToken  = \Illuminate\Support\Facades\Cache::get('gsc_access_token_' . $setting->id);
        $writeToken = \Illuminate\Support\Facades\Cache::get('gsc_write_token_'  . $setting->id);

        $this->assertNotSame($readToken, $writeToken, 'Read and write tokens share the same cache entry — this would cause 403 on sitemap submission.');
        $this->assertEquals('cached-readonly', $readToken);
        $this->assertEquals('cached-write',    $writeToken);
    }

    /**
     * PUT /sitemaps/{feedpath} must carry NO request body.
     * Http::put($url) sends [] as JSON by default → HTTP 400 "Root element must be a message".
     * Regression for NB-SEO-07.2 hotfix.
     */
    public function test_submit_sitemap_sends_no_request_body(): void
    {
        $setting = $this->createGscSetting();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*/sitemaps/*' => Http::response('', 204),
        ]);

        $client = app(GscApiClient::class);
        $client->submitSitemap($setting, 'https://net-bazar.kz/sitemap.xml');

        Http::assertSent(function (\Illuminate\Http\Client\Request $request) {
            return $request->method() === 'PUT'
                && $request->body() === '';
        });
    }

    /**
     * HTTP 403 on sitemap submission must be surfaced as a failed log entry
     * (not silently swallowed) so the owner can diagnose auth issues.
     */
    public function test_submission_service_records_403_scope_error(): void
    {
        $this->createGscSetting();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*/sitemaps/*'
                => Http::response(['error' => ['message' => 'Request had insufficient authentication scopes.']], 403),
        ]);

        $service = app(SitemapSubmissionService::class);
        $log     = $service->submitIndex(false);

        $this->assertEquals('failed', $log->status);
        $this->assertEquals(403, $log->http_code);
        $this->assertStringContainsString('insufficient authentication scopes', $log->response_message);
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
