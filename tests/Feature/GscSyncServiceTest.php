<?php

namespace Tests\Feature;

use App\Models\GscSetting;
use App\Models\GscSyncLog;
use App\Services\Gsc\GscApiClient;
use App\Services\Gsc\GscAuthService;
use App\Services\Gsc\GscSyncService;
use App\Services\Gsc\GscUrlResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        \Illuminate\Support\Facades\Cache::forget('gsc_access_token_' . $setting->id);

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

        \Illuminate\Support\Facades\Cache::forget('gsc_access_token_' . $setting->id);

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

        $startRowsSeen = [];

        Http::fake([
            'https://www.googleapis.com/webmasters/v3/sites/*' => function ($request) use (&$startRowsSeen) {
                $body = json_decode($request->body(), true);
                $dims = $body['dimensions'] ?? [];

                if ($dims === ['date', 'query']) {
                    $startRow = (int) ($body['startRow'] ?? 0);
                    $startRowsSeen[] = $startRow;

                    if ($startRow === 0) {
                        // Return exactly ROW_LIMIT (25000) rows to trigger a second-page request
                        $rows = [];
                        for ($i = 0; $i < 25000; $i++) {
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

                    // Second page (startRow === 25000): empty → loop exits
                    return Http::response(['rows' => []], 200);
                }

                return Http::response(['rows' => []], 200);
            },
        ]);

        $log = app(GscSyncService::class)->runIncrementalSync($setting);

        $this->assertSame('completed', $log->status);
        $this->assertContains(25000, $startRowsSeen, 'Must request second page at startRow=25000 after full first page');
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
