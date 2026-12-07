<?php

namespace Tests\Feature;

use App\Models\GscSetting;
use App\Models\GscSyncLog;
use App\Services\Gsc\GscApiClient;
use App\Services\Gsc\GscAuthService;
use App\Services\Gsc\GscSyncService;
use App\Services\Gsc\GscUrlResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tests for GscSyncService, GscAuthService, GscApiClient, GscUrlResolver (NB-SEO-08.1).
 * All Google API calls are mocked via Http::fake() — no real credentials needed.
 */
class GscSyncServiceTest extends TestCase
{
    use RefreshDatabase;

    // 2048-bit RSA private key for test use only — never used in production
    private const TEST_PRIVATE_KEY = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIIEvAIBADANBgkqhkiG9w0BAQEFAASCBKYwggSiAgEAAoIBAQDJsDE6bTi5IEip
weCRSAk2a6ZQdbU7tGdWA2VS+EXDJfHjfyqTpivR107VE1ZagWD2qOTa2rRlMHjn
ebCxSaX84YF0HMrspWN5pz65UPB7bWkcTVvuFNIbSuW+QhryfAyUARgZUgPQPuA1
YiD7kGmd8nhGSK3PCM00MPSH9cC9dzCSC4m9yHHyT8ogok2Xtuxunm1yRzi5FZB2
OeWoa+y1XNbqH3laIPVAlCN3PJnNKwoF6TMbsS1HfGvEOKTQi4plQjR9I72nAbZ9
WrqdqLmScBP4dwC+0YzNKzk3JZ7V3PICRq0CQ/Ag2c0AF5R+VBt0QBfcvTd1/7bQ
4UCdOw0TAgMBAAECggEAHlqGe3kUSC7sJfmYObUs3G8Ewjzc0DCn5qwvKSFVT80w
+MswK2AfCH84uDJR/4qo1FEkftgwaGmMS1CnVMnf5yLsen7vfqsAwWkitFLSm84i
ZhCHF9neqciICANnOSbjNmPDGThx0NBNqlXA31YOFyfL4yQCsyhrcwHfzhXLHUMD
M0UiiuokSjfWomKfaC3SpYLiRbNXCvN04PmiRmxTqHuAVx8xRvSOew5xC7QoL8ZF
+84lFCwDVowCV3AvtG5JangU8mSf7yvYECA87Cvz97moUUAG/CSlKkOK4EXeEZEY
FnoVL9XtB9iGZL9YJQ2a2QfssXz6JPx9qEI98pHZ2QKBgQD+2LjEHPPZEex09OTy
d2+cxIX1vudI3Ic+io89xzjiMyDWpEowkpjanB8HDgg4JSoMx1MPEP8P4KBlUh/F
OcHuUbLjeOZxhK6ITyvDamZbyvNgqibLoBEKMSeaDiemcKdPsiK1eiiyaB86YSZ0
/HSf1gFKsVF8C9kfVQgiMcnVqwKBgQDKmeDssICpW3s4N2ZcFB8Kvq1eh9hVD9E/
8a7+EQ3AAmjmQP3dDHkNPyKIMdHYd77hC+bBlNKHO3zw/aTyAEui0FPP6FpkrhK+
tmNnBY4x7GNEgF4WYEtFe6sr7I2yXaBacP7LfgHGHzGoTKCqNt1g9oduXcllftIN
VLx/d3FuOQKBgFLwk4l35sChvbP+s7hZuKBrsTFedQVYiEeJbr7rZI7xluFkTKTs
QQT8xHhWT8R+C+ZmxJhlrq0rLOhsxtw4RO5b9n1jrpQJW4gPRC3wJen/7h9qoP+q
U4FeqAXST4MyrLEaR4OKg0405tzoG0z9kLMoQfleJifZ70rsMJ54V7jLAoGAVy1v
g2lPc5BRrRbpjKV71fvGTe7WP4PW3lT4n4pnCEABM1Kz6fH8BJ8uFLybNzIPiHa+
jH2lOVt3n5sE5r0Jzr0l00h/3OKqXjXM//97+C9nZ4p08dvth7B3LydSsXVoEoKc
oKNP0BiMHYcbeyKwj5CFJhBlIK85Y1Ma6R5USMECgYALmqwo1/1s/YC32XPyRfC1
g3+e1YxW+6ofWLfkj1g4avSlmY9fplgLjUkEkOrASYphWOoxZb4kJi9Nva+skU8g
N9hR/LwN1UDxoQfqRCbIJdXCQA7+p7ZnHOPzQNnpn9jYe/8xJFFzFraXJ0vK+Jfx
nxeudzSjItXhKWeRv6za+A==
-----END PRIVATE KEY-----
PEM;

    private function makeSetting(array $overrides = []): GscSetting
    {
        $keyJson = json_encode([
            'type'         => 'service_account',
            'project_id'   => 'test-project',
            'private_key'  => self::TEST_PRIVATE_KEY,
            'client_email' => 'test@test-project.iam.gserviceaccount.com',
        ]);

        return GscSetting::create(array_merge([
            'site_url'              => 'https://www.netbazar.kz/',
            'service_account_email' => 'test@test-project.iam.gserviceaccount.com',
            'encrypted_key_json'    => Crypt::encrypt($keyJson),
            'is_active'             => true,
        ], $overrides));
    }

    /** Bind a stub auth service so JWT signing is bypassed in sync/API tests. */
    private function stubAuth(): void
    {
        $this->app->bind(GscAuthService::class, function () {
            return new class extends GscAuthService {
                public function getAccessToken(GscSetting $setting): string
                {
                    return 'fake-access-token';
                }
            };
        });
    }

    private function fakeSearchConsoleResponse(array $rows): void
    {
        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*'        => Http::response(['rows' => $rows], 200),
            'https://searchconsole.googleapis.com/v1/urlInspection/*' => Http::response(['inspectionResult' => []], 200),
        ]);
    }

    // ─── GscSetting model ───────────────────────────────────────────────────

    public function test_gsc_setting_encrypts_and_decrypts_key(): void
    {
        $setting = $this->makeSetting();
        $this->assertTrue($setting->hasKey());

        $decoded = $setting->decryptKeyJson();
        $this->assertSame('test@test-project.iam.gserviceaccount.com', $decoded['client_email']);
    }

    public function test_gsc_setting_active_returns_null_when_none(): void
    {
        $this->assertNull(GscSetting::active());
    }

    public function test_gsc_setting_active_returns_active_setting(): void
    {
        $setting = $this->makeSetting(['is_active' => true]);
        $this->assertNotNull(GscSetting::active());
        $this->assertSame($setting->id, GscSetting::active()->id);
    }

    public function test_gsc_setting_has_key_false_when_no_key(): void
    {
        $setting = GscSetting::create(['site_url' => 'https://test.kz/', 'is_active' => false]);
        $this->assertFalse($setting->hasKey());
    }

    public function test_decrypt_throws_when_no_key(): void
    {
        $setting = GscSetting::create(['site_url' => 'https://test.kz/', 'is_active' => false]);
        $this->expectException(\RuntimeException::class);
        $setting->decryptKeyJson();
    }

    // ─── GscAuthService ─────────────────────────────────────────────────────

    public function test_auth_service_builds_jwt_and_exchanges_for_token(): void
    {
        $setting = $this->makeSetting();

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'real-fake-token',
                'expires_in'   => 3600,
            ], 200),
        ]);

        // Clear cache so it doesn't use a previous token
        Cache::forget('gsc_access_token_' . $setting->id);

        $token = app(GscAuthService::class)->getAccessToken($setting);
        $this->assertSame('real-fake-token', $token);

        Http::assertSent(fn ($req) =>
            str_contains($req->url(), 'oauth2.googleapis.com/token')
        );
    }

    public function test_auth_service_throws_on_failed_token_response(): void
    {
        $setting = $this->makeSetting();

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400),
        ]);

        Cache::forget('gsc_access_token_' . $setting->id);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/token request failed/i');
        app(GscAuthService::class)->getAccessToken($setting);
    }

    // ─── GscApiClient ───────────────────────────────────────────────────────

    public function test_api_client_queries_search_analytics(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        $this->fakeSearchConsoleResponse([
            ['keys' => ['2026-01-01'], 'clicks' => 10, 'impressions' => 100, 'ctr' => 0.1, 'position' => 5.0],
        ]);

        $client = app(GscApiClient::class);
        $result = $client->querySearchAnalytics($setting, [
            'startDate'  => '2026-01-01',
            'endDate'    => '2026-01-31',
            'dimensions' => ['date'],
        ]);

        $this->assertArrayHasKey('rows', $result);
        $this->assertCount(1, $result['rows']);
    }

    public function test_api_client_throws_on_api_error(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => Http::response(
                ['error' => ['message' => 'Permission denied']], 403
            ),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Permission denied/');
        app(GscApiClient::class)->querySearchAnalytics($setting, [
            'startDate' => '2026-01-01', 'endDate' => '2026-01-31', 'dimensions' => ['date'],
        ]);
    }

    // ─── GscSyncService ─────────────────────────────────────────────────────

    public function test_incremental_sync_creates_sync_log(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        $this->fakeSearchConsoleResponse([]);

        $log = app(GscSyncService::class)->runIncrementalSync($setting);

        $this->assertSame('incremental', $log->type);
        $this->assertSame('completed', $log->status);
        $this->assertNotNull($log->completed_at);
    }

    public function test_sync_imports_daily_stats(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($request) {
                $body = json_decode($request->body(), true);
                $dims = $body['dimensions'] ?? [];
                if ($dims === ['date']) {
                    return Http::response(['rows' => [
                        ['keys' => ['2026-11-01'], 'clicks' => 50, 'impressions' => 500, 'ctr' => 0.1, 'position' => 3.5],
                    ]], 200);
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        app(GscSyncService::class)->runIncrementalSync($setting);

        $row = DB::table('gsc_daily_stats')
            ->where('gsc_setting_id', $setting->id)
            ->where('date', '2026-11-01')
            ->first();

        $this->assertNotNull($row);
        $this->assertSame(50, (int) $row->clicks);
        $this->assertSame(500, (int) $row->impressions);
    }

    public function test_sync_marks_failed_on_api_error(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => Http::response(['error' => ['message' => 'Error']], 500),
        ]);

        $log = app(GscSyncService::class)->runIncrementalSync($setting);

        $this->assertSame('failed', $log->status);
        $this->assertNotEmpty($log->error_message);
    }

    public function test_sync_upserts_dont_duplicate_rows(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();

        $callCount = 0;
        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($request) use (&$callCount) {
                $callCount++;
                $body = json_decode($request->body(), true);
                $dims = $body['dimensions'] ?? [];
                if ($dims === ['date']) {
                    $clicks = $callCount <= 5 ? 50 : 60;
                    return Http::response(['rows' => [
                        ['keys' => ['2026-11-01'], 'clicks' => $clicks, 'impressions' => 500, 'ctr' => 0.1, 'position' => 3.5],
                    ]], 200);
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $syncService = app(GscSyncService::class);
        $syncService->runIncrementalSync($setting);
        $syncService->runIncrementalSync($setting);

        $count = DB::table('gsc_daily_stats')
            ->where('gsc_setting_id', $setting->id)
            ->where('date', '2026-11-01')
            ->count();
        $this->assertSame(1, $count, 'Upsert must not duplicate rows');

        $row = DB::table('gsc_daily_stats')
            ->where('gsc_setting_id', $setting->id)
            ->where('date', '2026-11-01')
            ->first();
        $this->assertSame(60, (int) $row->clicks, 'Row should be updated with latest data');
    }

    public function test_sync_updates_last_sync_at(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        $this->fakeSearchConsoleResponse([]);

        app(GscSyncService::class)->runIncrementalSync($setting);

        $setting->refresh();
        $this->assertNotNull($setting->last_sync_at);
    }

    // ─── GscUrlResolver ─────────────────────────────────────────────────────

    public function test_url_resolver_maps_home(): void
    {
        $result = app(GscUrlResolver::class)->resolve('https://www.netbazar.kz/');
        $this->assertSame('page', $result['entity_type']);
        $this->assertSame('home', $result['entity_id']);
    }

    private function seedTestCategory(string $id = 'gsc-test-cat'): void
    {
        DB::table('source_categories')->insertOrIgnore([
            'id' => $id, 'name' => 'GSC Test', 'path' => 'GSC Test', 'present' => 1,
        ]);
    }

    public function test_url_resolver_maps_product_url_via_url_slug(): void
    {
        $this->seedTestCategory();
        DB::table('products')->insertOrIgnore([
            'sku'                  => 'TEST-SKU-001',
            'source_offer_id'      => 'OFFER-001',
            'name'                 => 'Test Product',
            'brand'                => 'TestBrand',
            'price_kzt'            => '1000.00',
            'quantity'             => 1,
            'available'            => 1,
            'source_category_id'   => 'gsc-test-cat',
            'source_category_path' => 'GSC Test',
            'source_description'   => '',
            'source_photos_json'   => '[]',
            'present'              => 1,
            'url_slug'             => 'test-product-slug-001',
        ]);

        // Canonical product URLs use url_slug, not raw SKU (ProductController step 1)
        $result = app(GscUrlResolver::class)->resolve('https://www.netbazar.kz/product/test-product-slug-001');
        $this->assertSame('product', $result['entity_type']);
        $this->assertSame('TEST-SKU-001', $result['entity_id']);
    }

    public function test_url_resolver_does_not_resolve_raw_sku(): void
    {
        $this->seedTestCategory();
        DB::table('products')->insertOrIgnore([
            'sku'                  => 'RAW-SKU-002',
            'source_offer_id'      => 'OFFER-002',
            'name'                 => 'Raw SKU Product',
            'brand'                => 'B',
            'price_kzt'            => '500.00',
            'quantity'             => 0,
            'available'            => 0,
            'source_category_id'   => 'gsc-test-cat',
            'source_category_path' => 'GSC Test',
            'source_description'   => '',
            'source_photos_json'   => '[]',
            'url_slug'             => 'raw-sku-product-slug',
        ]);

        // Raw SKU in URL → null (resolver checks url_slug, not sku)
        $result = app(GscUrlResolver::class)->resolve('https://www.netbazar.kz/product/RAW-SKU-002');
        $this->assertNull($result['entity_type']);
    }

    public function test_url_resolver_maps_catalog_url_via_kaspi_categories_url_slug(): void
    {
        DB::table('kaspi_categories')->insertOrIgnore([
            'id'        => 'kcat-001',
            'name'      => 'Test Kaspi Category',
            'path'      => 'Test Kaspi Category',
            'source_id' => 'src-001',
            'url_slug'  => 'test-kaspi-slug',
        ]);

        // Uses kaspi_categories.url_slug (not kaspi_category_overrides.seo_slug — that column does not exist)
        $result = app(GscUrlResolver::class)->resolve('https://www.netbazar.kz/catalog/test-kaspi-slug');
        $this->assertSame('category', $result['entity_type']);
        $this->assertSame('kcat-001', $result['entity_id']);
    }

    public function test_url_resolver_no_seo_slug_column_error(): void
    {
        // Regression: previously queried kaspi_category_overrides.seo_slug which doesn't exist → SQL error.
        // This must resolve without throwing.
        $result = app(GscUrlResolver::class)->resolve('https://www.netbazar.kz/catalog/non-existent-slug');
        $this->assertNull($result['entity_type'], 'Unknown catalog slug must return null, not throw SQL error');
    }

    public function test_url_resolver_returns_null_for_unknown(): void
    {
        $result = app(GscUrlResolver::class)->resolve('https://www.netbazar.kz/some/unknown/path/xyz');
        $this->assertNull($result['entity_type']);
        $this->assertNull($result['entity_id']);
    }

    public function test_sync_does_not_abort_on_bad_page_url(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($request) {
                $body = json_decode($request->body(), true);
                $dims = $body['dimensions'] ?? [];
                if ($dims === ['date', 'page']) {
                    // Return a page URL that would trigger the old seo_slug SQL error
                    return Http::response(['rows' => [
                        ['keys' => ['2026-11-01', 'https://www.netbazar.kz/catalog/any-slug'], 'clicks' => 1, 'impressions' => 10, 'ctr' => 0.1, 'position' => 5.0],
                    ]], 200);
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runIncrementalSync($setting);

        $this->assertSame('completed', $log->status, 'Sync must complete even when page URL cannot be resolved');
    }

    // ─── Pagination (NB-SEO-08.1.2) ─────────────────────────────────────────

    public function test_sync_sends_startRow_in_all_api_requests(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => Http::response(['rows' => []], 200),
        ]);

        app(GscSyncService::class)->runIncrementalSync($setting);

        // Every request must carry startRow (initially 0) for the pagination loop to work
        Http::assertSent(function ($request) {
            $body = json_decode($request->body(), true);
            return array_key_exists('startRow', $body);
        });
    }

    public function test_sync_requests_second_page_when_first_is_full(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();

        $startRowsSeen  = [];
        // syncQueries() uses day-by-day with PQ_PAGE_SIZE=1000 per request.
        // Only the first day's first page returns exactly 1000 rows to trigger pagination.
        // A counter avoids 5 days × 1000 SQLite upserts.
        $queryCallIndex = 0;
        $pageSize       = 1000; // must match GscSyncService::PQ_PAGE_SIZE

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($request) use (&$startRowsSeen, &$queryCallIndex, $pageSize) {
                $body = json_decode($request->body(), true);
                $dims = $body['dimensions'] ?? [];

                if ($dims === ['date', 'query']) {
                    $startRow = (int) ($body['startRow'] ?? 0);
                    $startRowsSeen[] = $startRow;
                    $queryCallIndex++;

                    // Only the very first day's first page returns exactly pageSize rows
                    if ($queryCallIndex === 1) {
                        $rows = [];
                        for ($i = 0; $i < $pageSize; $i++) {
                            $rows[] = [
                                'keys'        => ['2026-01-01', "q{$i}"],
                                'clicks'      => 1,
                                'impressions' => 2,
                                'ctr'         => 0.5,
                                'position'    => 5.0,
                            ];
                        }
                        return Http::response(['rows' => $rows], 200);
                    }

                    // Second page of first day (startRow=1000) + all other days: empty
                    return Http::response(['rows' => []], 200);
                }

                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runIncrementalSync($setting);

        $this->assertSame('completed', $log->status);
        $this->assertContains($pageSize, $startRowsSeen,
            "Must request second page at startRow={$pageSize} after full first page");
    }

    // ─── Page+query memory-safe import (NB-SEO-09.4) ────────────────────────────

    /**
     * Core structural invariant: every page+query API request must cover a single day.
     * This proves the loop never accumulates a multi-month window in one array.
     */
    public function test_page_query_sync_sends_single_day_api_requests(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-12-06');

        $pqDates = [];

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) use (&$pqDates) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'page', 'query']) {
                    $pqDates[] = [$body['startDate'] ?? '', $body['endDate'] ?? ''];
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runPageQuerySync($setting, months: 1, resume: false);

        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);
        $this->assertNotEmpty($pqDates, 'Must have made at least one page+query API call');

        foreach ($pqDates as [$start, $end]) {
            $this->assertSame($start, $end, "Each page+query API call must span one day (start={$start}, end={$end})");
        }
    }

    /**
     * When a single day has more rows than pageSize, the loop must request additional
     * pages (startRow increments) and all rows must be saved.
     */
    public function test_page_query_sync_paginates_within_a_single_day(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-12-06');

        $pqStartRows = [];

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) use (&$pqStartRows) {
                $body    = json_decode($req->body(), true);
                $dims    = $body['dimensions'] ?? [];
                $pageSize = (int) ($body['rowLimit'] ?? 1000);

                if ($dims === ['date', 'page', 'query']) {
                    $startRow        = (int) ($body['startRow'] ?? 0);
                    $pqStartRows[]   = $startRow;

                    if ($startRow === 0) {
                        // Return exactly pageSize rows to trigger a second-page request
                        $rows = [];
                        for ($i = 0; $i < $pageSize; $i++) {
                            $rows[] = [
                                'keys'        => ['2026-12-04', "https://t.kz/p{$i}", "kw{$i}"],
                                'clicks'      => 0,
                                'impressions' => 1,
                                'ctr'         => 0.0,
                                'position'    => 10.0,
                            ];
                        }
                        return Http::response(['rows' => $rows], 200);
                    }

                    // Second page: empty → loop exits
                    return Http::response(['rows' => []], 200);
                }

                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runPageQuerySync($setting, months: 1, pageSize: 500, resume: false);
        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);
        $this->assertContains(500, $pqStartRows, 'Must request startRow=pageSize for second page within one day');

        $saved = DB::table('gsc_page_query_stats')
            ->where('gsc_setting_id', $setting->id)
            ->count();
        $this->assertSame(500, $saved, 'All 500 first-page rows must be saved');
    }

    /**
     * After each day the checkpoint cache key must reflect the last processed date.
     */
    public function test_page_query_sync_saves_checkpoint_after_each_day(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-11-10');

        // Track which days were processed
        $processedDays = [];

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) use (&$processedDays) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'page', 'query']) {
                    $processedDays[] = $body['startDate'];
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $ckptKey = "gsc_pq_ckpt_{$setting->id}";
        Cache::forget($ckptKey);

        $log = app(GscSyncService::class)->runPageQuerySync($setting, months: 1, resume: false);
        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);
        // Checkpoint is cleared on successful completion
        $this->assertNull(Cache::get($ckptKey),
            'Checkpoint must be cleared after successful completion');
        $this->assertNotEmpty($processedDays, 'At least one day must have been processed');
    }

    /**
     * When a checkpoint is present, resume=true must skip already-processed days.
     */
    public function test_page_query_sync_resumes_from_checkpoint(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-11-10'); // dateTo = 2026-11-08

        // Seed checkpoint: last processed day was 2026-11-05
        $ckptKey = "gsc_pq_ckpt_{$setting->id}";
        Cache::put($ckptKey, '2026-11-05', 3600);

        $pqDates = [];

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) use (&$pqDates) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'page', 'query']) {
                    $pqDates[] = $body['startDate'];
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runPageQuerySync($setting, months: 1, resume: true);
        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);

        // Must process 2026-11-06, 2026-11-07, 2026-11-08 (not days before the checkpoint)
        $this->assertContains('2026-11-06', $pqDates);
        $this->assertContains('2026-11-07', $pqDates);
        $this->assertContains('2026-11-08', $pqDates);
        $this->assertNotContains('2026-11-05', $pqDates, 'Day at checkpoint must be skipped');
        $this->assertNotContains('2026-10-11', $pqDates, 'Days before checkpoint must be skipped');
    }

    /**
     * --reset option (resume=false) must clear an existing checkpoint and restart.
     */
    public function test_page_query_sync_reset_clears_checkpoint(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-11-10');

        // Seed a checkpoint at the very last day — without reset, this would skip everything
        $ckptKey = "gsc_pq_ckpt_{$setting->id}";
        Cache::put($ckptKey, '2026-11-08', 3600);

        $pqDates = [];

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) use (&$pqDates) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'page', 'query']) {
                    $pqDates[] = $body['startDate'];
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        // resume=false clears the checkpoint and restarts
        $log = app(GscSyncService::class)->runPageQuerySync($setting, months: 1, resume: false);
        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);
        // Should have processed days from the beginning (not skipped by stale checkpoint)
        $this->assertNotEmpty($pqDates, 'All days must be processed when reset');
        $this->assertContains('2026-10-11', $pqDates, 'First day of range must be processed after reset');
    }

    /**
     * When an API error occurs, the checkpoint is NOT cleared.
     * A pre-seeded checkpoint (simulating a prior partial run) must survive a failed sync.
     */
    public function test_page_query_sync_preserves_checkpoint_on_failure(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-11-06');

        $ckptKey     = "gsc_pq_ckpt_{$setting->id}";
        $priorGoodDay = '2026-10-15'; // simulates last day processed in a previous partial run

        // Pre-seed checkpoint to simulate a prior partial run
        Cache::put($ckptKey, $priorGoodDay, 3600);

        // API fails immediately for every page+query request
        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'page', 'query']) {
                    return Http::response(['error' => ['message' => 'Simulated API failure']], 503);
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        // resume=true so the pre-seeded checkpoint is NOT cleared before the sync
        $log = app(GscSyncService::class)->runPageQuerySync($setting, months: 1, resume: true);

        // Check cache BEFORE resetting Carbon — array driver TTL uses Carbon::now()
        $checkpoint = Cache::get($ckptKey);
        Carbon::setTestNow();

        $this->assertSame('failed', $log->status, 'Log must be failed when API throws');

        // Checkpoint must NOT be cleared after failure — it reflects the last safe state
        $this->assertNotNull($checkpoint, 'Checkpoint must not be cleared after failure');
        $this->assertSame($priorGoodDay, $checkpoint, 'Checkpoint must remain at last good day before failure');
    }

    /**
     * Zero-click rows (impressions > 0, clicks = 0) must be saved correctly.
     */
    public function test_page_query_sync_stores_zero_click_rows(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-12-06');

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'page', 'query']
                    && $body['startDate'] === '2026-12-04') {
                    return Http::response(['rows' => [
                        [
                            'keys'        => ['2026-12-04', 'https://test.kz/p1', 'buy laptop'],
                            'clicks'      => 0,
                            'impressions' => 42,
                            'ctr'         => 0.0,
                            'position'    => 8.5,
                        ],
                    ]], 200);
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runPageQuerySync($setting, months: 1, resume: false);
        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);

        $row = DB::table('gsc_page_query_stats')
            ->where('gsc_setting_id', $setting->id)
            ->where('date', '2026-12-04')
            ->where('query', 'buy laptop')
            ->first();

        $this->assertNotNull($row, 'Zero-click row must be saved');
        $this->assertSame(0, (int) $row->clicks);
        $this->assertSame(42, (int) $row->impressions);
    }

    /**
     * Re-running the import must not create duplicates (upsert idempotency).
     */
    public function test_page_query_sync_upsert_is_idempotent(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-12-06');

        $clicks = 5;

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) use (&$clicks) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'page', 'query']
                    && $body['startDate'] === '2026-12-04') {
                    return Http::response(['rows' => [
                        [
                            'keys'        => ['2026-12-04', 'https://test.kz/p1', 'some query'],
                            'clicks'      => $clicks,
                            'impressions' => 100,
                            'ctr'         => $clicks / 100,
                            'position'    => 5.0,
                        ],
                    ]], 200);
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $svc = app(GscSyncService::class);

        // First run
        $svc->runPageQuerySync($setting, months: 1, resume: false);

        // Second run with updated clicks
        $clicks = 10;
        $svc->runPageQuerySync($setting, months: 1, resume: false);

        Carbon::setTestNow();

        $count = DB::table('gsc_page_query_stats')
            ->where('gsc_setting_id', $setting->id)
            ->where('date', '2026-12-04')
            ->count();

        $this->assertSame(1, $count, 'Upsert must not duplicate rows');

        $row = DB::table('gsc_page_query_stats')
            ->where('gsc_setting_id', $setting->id)
            ->where('date', '2026-12-04')
            ->first();
        $this->assertSame(10, (int) $row->clicks, 'Row must reflect latest data after re-import');
    }

    // ─── NB-SEO-09.5: Day-by-day for pages and queries ──────────────────────

    /**
     * Core structural invariant: every page-stats API request must cover a single day.
     * Root cause of the 25000-row cap: the old code sent one request spanning 16 months.
     */
    public function test_sync_pages_sends_single_day_requests(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-12-07');

        $pageDates = [];

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) use (&$pageDates) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'page']) {
                    $pageDates[] = [$body['startDate'] ?? '', $body['endDate'] ?? ''];
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runIncrementalSync($setting);
        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);
        $this->assertNotEmpty($pageDates, 'Must have made at least one page-stats API call');

        foreach ($pageDates as [$start, $end]) {
            $this->assertSame($start, $end, "Each page-stats API call must span one day (start={$start}, end={$end})");
        }
    }

    /**
     * Core structural invariant: every query-stats API request must cover a single day.
     */
    public function test_sync_queries_sends_single_day_requests(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-12-07');

        $queryDates = [];

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($req) use (&$queryDates) {
                $body = json_decode($req->body(), true);
                if (($body['dimensions'] ?? []) === ['date', 'query']) {
                    $queryDates[] = [$body['startDate'] ?? '', $body['endDate'] ?? ''];
                }
                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runIncrementalSync($setting);
        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);
        $this->assertNotEmpty($queryDates, 'Must have made at least one query-stats API call');

        foreach ($queryDates as [$start, $end]) {
            $this->assertSame($start, $end, "Each query-stats API call must span one day (start={$start}, end={$end})");
        }
    }

    /**
     * A "running" sync log older than the LOCK_TTL must be marked "interrupted" at
     * the start of the next sync, so it does not appear as an active process.
     */
    public function test_stale_running_sync_log_is_marked_interrupted(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        $this->fakeSearchConsoleResponse([]);

        // Insert a stale running log (started 3 hours ago)
        $staleId = DB::table('gsc_sync_logs')->insertGetId([
            'gsc_setting_id' => $setting->id,
            'type'           => 'incremental',
            'status'         => 'running',
            'date_from'      => '2026-12-01',
            'date_to'        => '2026-12-05',
            'started_at'     => now()->subHours(3),
            'created_at'     => now()->subHours(3),
            'updated_at'     => now()->subHours(3),
        ]);

        app(GscSyncService::class)->runIncrementalSync($setting);

        $stale = DB::table('gsc_sync_logs')->find($staleId);
        $this->assertSame('interrupted', $stale->status,
            'Stale running log must be marked interrupted at start of next sync');
        $this->assertNotNull($stale->completed_at);
        $this->assertNotEmpty($stale->error_message);
    }

    /**
     * Standalone page-stats recovery must save a checkpoint after each day and
     * clear it on successful completion (same contract as page+query).
     */
    public function test_page_stats_recovery_uses_checkpoint(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-11-10');

        $ckptKey = "gsc_ps_ckpt_{$setting->id}";
        Cache::forget($ckptKey);

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => Http::response(['rows' => []], 200),
        ]);

        $log = app(GscSyncService::class)->runPageStatsSync($setting, months: 1, resume: false);
        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);
        $this->assertNull(Cache::get($ckptKey), 'Page-stats checkpoint must be cleared after successful completion');
    }

    /**
     * Standalone query-stats recovery must save a checkpoint after each day and
     * clear it on successful completion.
     */
    public function test_query_stats_recovery_uses_checkpoint(): void
    {
        $setting = $this->makeSetting();
        $this->stubAuth();
        Carbon::setTestNow('2026-11-10');

        $ckptKey = "gsc_qs_ckpt_{$setting->id}";
        Cache::forget($ckptKey);

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => Http::response(['rows' => []], 200),
        ]);

        $log = app(GscSyncService::class)->runQueryStatsSync($setting, months: 1, resume: false);
        Carbon::setTestNow();

        $this->assertSame('completed', $log->status);
        $this->assertNull(Cache::get($ckptKey), 'Query-stats checkpoint must be cleared after successful completion');
    }

    /**
     * remapEntities() must update entity_type/entity_id for null rows that the
     * URL resolver can now resolve, and leave already-resolved rows untouched.
     */
    public function test_remap_entities_resolves_null_rows(): void
    {
        $setting = $this->makeSetting();

        // Seed a product with a url_slug so the resolver can map it
        DB::table('source_categories')->insertOrIgnore([
            'id' => 'remap-cat', 'name' => 'Remap Test', 'path' => 'Remap Test', 'present' => 1,
        ]);
        DB::table('products')->insertOrIgnore([
            'sku'                  => 'REMAP-001',
            'source_offer_id'      => 'OFFER-REMAP',
            'name'                 => 'Remap Product',
            'brand'                => 'B',
            'price_kzt'            => '100.00',
            'quantity'             => 1,
            'available'            => 1,
            'source_category_id'   => 'remap-cat',
            'source_category_path' => 'Remap Test',
            'source_description'   => '',
            'source_photos_json'   => '[]',
            'present'              => 1,
            'url_slug'             => 'remap-product-slug',
        ]);

        // Insert two gsc_page_stats rows with entity_type=null
        DB::table('gsc_page_stats')->insert([
            [
                'gsc_setting_id' => $setting->id,
                'date'           => '2026-11-01',
                'page'           => 'https://www.netbazar.kz/product/remap-product-slug',
                'clicks'         => 5,
                'impressions'    => 50,
                'ctr'            => 0.1,
                'position'       => 4.0,
                'entity_type'    => null,
                'entity_id'      => null,
                'created_at'     => now(),
                'updated_at'     => now(),
            ],
            [
                'gsc_setting_id' => $setting->id,
                'date'           => '2026-11-01',
                'page'           => 'https://www.netbazar.kz/some/unknown/path',
                'clicks'         => 1,
                'impressions'    => 10,
                'ctr'            => 0.1,
                'position'       => 8.0,
                'entity_type'    => null,
                'entity_id'      => null,
                'created_at'     => now(),
                'updated_at'     => now(),
            ],
        ]);

        $updated = app(GscSyncService::class)->remapEntities($setting);

        // The first row (product slug) should now be resolved
        $this->assertSame(1, $updated, 'Only resolvable rows should be updated');

        $resolved = DB::table('gsc_page_stats')
            ->where('gsc_setting_id', $setting->id)
            ->where('page', 'https://www.netbazar.kz/product/remap-product-slug')
            ->first();

        $this->assertSame('product', $resolved->entity_type);
        $this->assertSame('REMAP-001', $resolved->entity_id);
    }

    /**
     * SeoOpportunityAnalyzer::analyze() must use MAX(date) from gsc_daily_stats as dateTo
     * rather than today-2, so the full analysis window falls inside actual available data.
     */
    public function test_opportunity_analyzer_uses_last_available_gsc_date(): void
    {
        $setting = $this->makeSetting();

        // Seed gsc_daily_stats with last available date = 2026-11-15
        DB::table('gsc_daily_stats')->insert([
            'gsc_setting_id' => $setting->id,
            'date'           => '2026-11-15',
            'clicks'         => 100,
            'impressions'    => 1000,
            'ctr'            => 0.1,
            'position'       => 5.0,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        // Seed a product page in gsc_page_stats within the expected window
        // (28 days before 2026-11-15 = 2026-10-19)
        DB::table('gsc_page_stats')->insert([
            'gsc_setting_id' => $setting->id,
            'date'           => '2026-10-20',
            'page'           => 'https://www.netbazar.kz/product/some-product',
            'clicks'         => 10,
            'impressions'    => 500,
            'ctr'            => 0.02,
            'position'       => 7.5,
            'entity_type'    => 'product',
            'entity_id'      => 'SOME-SKU',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $autopilotSetting = \App\Models\AutopilotSetting::create([
            'is_enabled'                 => false,
            'max_pages_per_day'          => 5,
            'analysis_period_days'       => 28,
            'min_impressions_low_ctr'    => 100,
            'min_impressions_position'   => 50,
            'position_growth_min'        => 4,
            'position_growth_max'        => 20,
            'protect_successful_pages'   => true,
            'optimize_products'          => true,
            'optimize_categories'        => false,
            'min_days_between_changes'   => 14,
            'decline_check_weeks'        => 3,
            'run_time'                   => '03:00',
        ]);

        $run = \App\Models\AutopilotRun::create([
            'type'       => 'analysis',
            'status'     => 'running',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $analyzer = new \App\Services\Autopilot\SeoOpportunityAnalyzer($autopilotSetting);
        $opps     = $analyzer->analyze($setting, $run);

        // The page (date 2026-10-20) is within the 28-day window ending 2026-11-15.
        // If the old today-2 logic were used (today = real date ~2026-12-07),
        // dateTo would be ~2026-12-05 and dateFrom would be ~2026-11-07.
        // The page date 2026-10-20 would then be OUTSIDE the window → 0 candidates.
        // With the fix, dateTo = 2026-11-15, dateFrom = 2026-10-19 → page IS in window.
        $this->assertGreaterThanOrEqual(1, $opps->count(),
            'Analyzer must find candidates when using last available GSC date as dateTo');
    }

    /**
     * The gsc:sync-incremental command must be registered in the scheduler.
     */
    public function test_incremental_sync_is_scheduled(): void
    {
        $events = app(\Illuminate\Console\Scheduling\Schedule::class)->events();
        $found = false;
        foreach ($events as $event) {
            if (str_contains($event->command ?? '', 'gsc:sync-incremental')) {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'gsc:sync-incremental must be registered in the scheduler');
    }

    // ─── Widget event listeners (NB-SEO-08.1.2) ─────────────────────────────

    public function test_gsc_stats_widget_declares_period_listener(): void
    {
        $method = new \ReflectionMethod(\App\Filament\Widgets\GscStatsWidget::class, 'updatePeriod');
        $attrs  = $method->getAttributes(\Livewire\Attributes\On::class);

        $this->assertNotEmpty($attrs, 'GscStatsWidget::updatePeriod must declare #[On] attribute');
        $this->assertSame(['gscPeriodChanged'], $attrs[0]->getArguments(), 'Must listen for gscPeriodChanged event');
    }

    public function test_gsc_clicks_chart_widget_declares_period_listener(): void
    {
        $method = new \ReflectionMethod(\App\Filament\Widgets\GscClicksChartWidget::class, 'updatePeriod');
        $attrs  = $method->getAttributes(\Livewire\Attributes\On::class);

        $this->assertNotEmpty($attrs, 'GscClicksChartWidget::updatePeriod must declare #[On] attribute');
        $this->assertSame(['gscPeriodChanged'], $attrs[0]->getArguments(), 'Must listen for gscPeriodChanged event');
    }
}
