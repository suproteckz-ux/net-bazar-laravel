<?php

namespace Tests\Feature;

use App\Models\AutopilotSetting;
use App\Models\GscSetting;
use App\Services\Seo\IndexablePages;
use App\Services\Seo\PageAudit;
use App\Services\Seo\SeoStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SeoPublicAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_readiness_is_read_only_and_fails_closed(): void
    {
        Http::preventStrayRequests();
        $service = app(SeoStatus::class);
        $this->assertCount(14, $service->rows());
        $this->assertNotEmpty($service->blockers());
        $this->assertFalse((bool) AutopilotSetting::current()->kaspi_cat_seo_enabled);
        Http::assertNothingSent();
    }

    public function test_host_limit_stops_http_across_batches(): void
    {
        Queue::fake();
        config(['app.url' => 'https://example.org']);
        Http::fake(['*' => Http::response('', 508)]);
        $service = app(PageAudit::class);
        $service->start(false);
        $id = DB::table('seo_crawls')->value('id');
        $service->step($id);
        $service->step($id);
        Http::assertSentCount(1);
        $this->assertDatabaseHas('seo_checks', ['state' => 'ERROR']);
        $this->assertDatabaseHas('seo_checks', ['state' => 'queued']);
    }

    public function test_crawl(): void
    {
        Queue::fake();
        config(['app.url' => 'https://example.org']);
        Http::preventStrayRequests();
        Http::fake([
            'https://example.org/robots.txt' => Http::response("User-agent: *\nDisallow: /contacts"),
            'https://example.org/sitemap.xml' => Http::response('<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://example.org/sitemap-pages.xml</loc></sitemap></sitemapindex>'),
            'https://example.org/sitemap-pages.xml' => Http::response('<urlset><url><loc>https://example.org/</loc></url><url><loc>https://example.org/</loc></url></urlset>'),
            'https://example.org/contacts' => Http::response('missing', 404),
            'https://example.org/*' => Http::response('<html><head><title>Demo</title><link rel="canonical" href="https://example.org/about"><meta name="robots" content="noindex"></head><body><h1>Main</h1><a href="https://outside.test/">Offsite</a></body></html>'),
        ]);
        $service = app(PageAudit::class);
        $service->start(true);
        $id = DB::table('seo_crawls')->value('id');
        $service->start(true);
        $this->assertDatabaseCount('seo_crawls', 1);
        for ($i = 0; $i < 8; $i++) {
            $service->step($id);
            $this->travel(1)->minutes();
        }
        $this->assertDatabaseHas('seo_crawls', ['state' => 'completed']);
        $this->assertDatabaseHas('seo_checks', ['url' => 'https://example.org/contacts', 'state' => 'ERROR']);
        $issues = fn ($path) => implode(' ', json_decode(DB::table('seo_checks')->where('url', 'https://example.org'.$path)->value('issues'), true));
        $this->assertStringContainsString('canonical', $issues('/'));
        $this->assertStringContainsString('noindex', $issues('/'));
        $this->assertStringContainsString('дубль', $issues('/sitemap-pages.xml'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'outside.test'));
    }

    public function test_retry_only_errors_and_finish_in_last_batch(): void
    {
        Queue::fake();
        config(['queue.default' => 'database', 'app.url' => 'https://example.org']);
        $url = 'https://example.org/supplier-images/'.str_repeat('a', 64);
        Http::fake([$url => Http::response('', 200, ['Content-Type' => 'image/jpeg'])]);
        Http::preventStrayRequests();
        $audit = app(PageAudit::class);
        $audit->start(true);
        $id = DB::table('seo_crawls')->value('id');
        DB::table('seo_checks')->update(['state' => 'PASS', 'facts' => '[]', 'issues' => '[]']);
        DB::table('seo_checks')->insert(['crawl_id' => $id, 'url' => $url, 'digest' => hash('sha256', $url),
            'kind' => 'image', 'state' => 'ERROR', 'issues' => '["HTTP 503"]']);
        DB::table('seo_crawls')->update(['state' => 'completed']);
        $this->artisan('seo:crawl-errors')->assertSuccessful();
        $this->assertStringNotContainsString('Обход URL №', implode(' ', app(SeoStatus::class)->blockers()));
        $html = view('filament.seo-crawls')->render();
        $this->assertStringContainsString('HTTP 503', $html);
        $this->artisan('seo:crawl-errors --retry='.$id)->assertSuccessful();
        $this->assertSame(1, DB::table('seo_checks')->where('state', 'queued')->count());
        $audit->step($id);
        Http::assertSentCount(1);
        $this->assertDatabaseHas('seo_checks', ['url' => $url, 'state' => 'PASS']);
        $this->assertDatabaseHas('seo_crawls', ['state' => 'completed']);
    }

    public function test_connection_retries_are_bounded_and_leave_http_errors_alone(): void
    {
        Queue::fake();
        config(['queue.default' => 'database', 'app.url' => 'https://example.org']);
        Http::fake(['*' => Http::failedConnection()]);
        $audit = app(PageAudit::class);
        $audit->start(true);
        $id = DB::table('seo_crawls')->value('id');
        $q = DB::table('seo_checks');
        (clone $q)->update(['state' => 'PASS', 'facts' => '[]', 'issues' => '[]']);
        (clone $q)->where('kind', 'map')->update(['state' => 'ERROR', 'issues' => '["HTTP 404"]']);
        (clone $q)->where('kind', 'robots')->update(['state' => 'ERROR', 'issues' => '["ConnectionException"]']);
        $this->artisan("seo:crawl-errors --retry=$id --connections=1")->assertSuccessful();
        foreach ([10, 30] as $seconds) {
            $audit->step($id);
            $this->assertDatabaseHas('seo_checks', ['kind' => 'robots', 'state' => 'queued']);
            $this->travel($seconds)->seconds();
        }
        $audit->step($id);
        $this->assertDatabaseHas('seo_checks', ['kind' => 'robots', 'state' => 'ERROR']);
        $this->assertDatabaseHas('seo_checks', ['kind' => 'map', 'state' => 'ERROR']);
        $this->assertDatabaseHas('seo_crawls', ['state' => 'completed']);
        $this->assertStringContainsString('ошибок 2', implode(' ', app(SeoStatus::class)->blockers()));
    }

    public function test_running_full_crawl_requires_all_critical_results_only(): void
    {
        Queue::fake();
        app(PageAudit::class)->start(true);
        $checks = DB::table('seo_checks');
        (clone $checks)->where('kind', '!=', 'target')->update(['state' => 'WARNING']);
        $blockers = fn () => implode(' ', app(SeoStatus::class)->blockers());
        $this->assertDatabaseHas('seo_checks', ['kind' => 'target', 'state' => 'queued']);
        $this->assertStringNotContainsString('Обход URL №', $blockers());
        $this->artisan('seo:crawl-errors')->expectsOutputToContain('Фон · target queued')->assertSuccessful();
        foreach (['map' => 'queued', 'robots' => 'ERROR', 'page' => 'SKIPPED'] as $kind => $state) {
            (clone $checks)->where('kind', $kind)->update(['state' => $state]);
            $this->assertStringContainsString('Обход URL №', $blockers());
            (clone $checks)->where('kind', $kind)->update(['state' => 'PASS']);
        }
        (clone $checks)->where('kind', 'page')->delete();
        $this->assertStringContainsString('Обход URL №', $blockers());
    }

    public function test_gsc_coverage_keeps_all_urls(): void
    {
        config(['app.url' => 'https://example.org']);
        $g = GscSetting::create(['site_url' => 'https://example.org', 'is_active' => true]);
        foreach (['/about', '/gone', '/search?q=1'] as $i => $path) {
            DB::table('gsc_page_stats')->insert(['gsc_setting_id' => $g->id, 'date' => '2026-12-10', 'page' => 'https://example.org'.$path, 'clicks' => 1, 'impressions' => 10, 'ctr' => 0.1, 'position' => 2, 'entity_type' => $i ? null : 'page', 'entity_id' => $i ? null : 'about']);
        }
        $data = app(IndexablePages::class)->coverage($g->id, '2026-12-10', '2026-12-16');
        $this->assertSame([3, 1, 2, 33.33], $data['summary']['История GSC']);
        $this->assertCount(2, $data['issues']);
        $this->assertSame(1, $data['summary']['Актуальные в периоде'][0]);
    }
}
