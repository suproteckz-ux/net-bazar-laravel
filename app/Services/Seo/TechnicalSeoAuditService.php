<?php

namespace App\Services\Seo;

use App\Models\TechnicalSeoAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Runs a set of technical SEO checks against the production site.
 * Designed for shared hosting: batched, non-destructive, no SSH required.
 * Checks are performed against the site_url from config('netbazar.contact.site_url').
 */
class TechnicalSeoAuditService
{
    private string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = rtrim(config('netbazar.contact.site_url'), '/');
    }

    public function run(bool $isAuto = false): TechnicalSeoAudit
    {
        $audit = TechnicalSeoAudit::create([
            'status'     => 'running',
            'is_auto'    => $isAuto,
            'started_at' => now(),
        ]);

        try {
            $results = [];

            // 1. robots.txt
            $results[] = $this->checkRobotsTxt();

            // 2. sitemap.xml
            $results[] = $this->checkSitemap();

            // 3. HTTPS redirect
            $results[] = $this->checkHttpsRedirect();

            // 4. Canonical URL consistency
            $results[] = $this->checkCanonicalConsistency();

            // 5. Structured data presence (sample)
            $results[] = $this->checkStructuredData();

            // 6. Open Graph tags (sample)
            $results[] = $this->checkOpenGraph();

            // 7. Products missing canonical
            $results[] = $this->checkProductsWithoutCanonical();

            // 8. SEO coverage
            $results[] = $this->checkSeoCoverage();

            // 9. URL slug coverage
            $results[] = $this->checkSlugCoverage();

            // 10. APP_URL / site_url consistency
            $results[] = $this->checkDomainConsistency();

            $summary = $this->buildSummary($results);

            $audit->markCompleted([
                'results'       => $results,
                'summary'       => $summary,
                'checks_passed' => $summary['passed'],
                'checks_warned' => $summary['warned'],
                'checks_failed' => $summary['failed'],
            ]);

        } catch (\Throwable $e) {
            $audit->markFailed($e->getMessage());
            Log::error('TechnicalSeoAudit failed', ['error' => $e->getMessage()]);
        }

        return $audit;
    }

    // ── Individual checks ─────────────────────────────────────────────────────

    private function checkRobotsTxt(): array
    {
        $url = $this->baseUrl . '/robots.txt';
        try {
            $r = Http::timeout(10)->get($url);
            if (!$r->successful()) {
                return $this->check('robots_txt', 'fail', "robots.txt недоступен (HTTP {$r->status()})", $url);
            }
            $body = $r->body();
            if (!str_contains($body, 'Sitemap:')) {
                return $this->check('robots_txt', 'warn', 'robots.txt не содержит директиву Sitemap:', $url);
            }
            if (str_contains(strtolower($body), 'disallow: /') && !str_contains($body, 'User-agent')) {
                return $this->check('robots_txt', 'warn', 'robots.txt содержит широкую директиву Disallow без User-agent.', $url);
            }
            return $this->check('robots_txt', 'pass', 'robots.txt доступен и содержит директиву Sitemap:', $url);
        } catch (\Throwable $e) {
            return $this->check('robots_txt', 'fail', 'robots.txt недоступен: ' . $e->getMessage(), $url);
        }
    }

    private function checkSitemap(): array
    {
        $url = $this->baseUrl . '/sitemap.xml';
        try {
            $r = Http::timeout(15)->get($url);
            if (!$r->successful()) {
                return $this->check('sitemap', 'fail', "sitemap.xml недоступен (HTTP {$r->status()})", $url);
            }
            $body = $r->body();
            if (!str_contains($body, '<sitemapindex') && !str_contains($body, '<urlset')) {
                return $this->check('sitemap', 'fail', 'sitemap.xml не является валидным XML-файлом.', $url);
            }
            $count = substr_count($body, '<sitemap>');
            return $this->check('sitemap', 'pass', "sitemap.xml доступен, {$count} дочерних sitemap.", $url);
        } catch (\Throwable $e) {
            return $this->check('sitemap', 'fail', 'sitemap.xml недоступен: ' . $e->getMessage(), $url);
        }
    }

    private function checkHttpsRedirect(): array
    {
        if (!str_starts_with($this->baseUrl, 'https://')) {
            return $this->check('https_redirect', 'warn', 'APP site_url не использует HTTPS.', $this->baseUrl);
        }
        $httpUrl = 'http://' . parse_url($this->baseUrl, PHP_URL_HOST) . '/';
        try {
            $r = Http::timeout(10)->withoutRedirecting()->get($httpUrl);
            $location = $r->header('Location') ?? '';
            if ($r->redirect() && str_starts_with($location, 'https://')) {
                return $this->check('https_redirect', 'pass', 'HTTP→HTTPS редирект работает корректно.', $httpUrl);
            }
            if ($r->status() >= 200 && $r->status() < 400) {
                return $this->check('https_redirect', 'warn', 'HTTP не редиректит на HTTPS.', $httpUrl);
            }
            return $this->check('https_redirect', 'pass', 'HTTP→HTTPS редирект настроен.', $httpUrl);
        } catch (\Throwable) {
            return $this->check('https_redirect', 'warn', 'Не удалось проверить HTTP→HTTPS редирект.', $httpUrl);
        }
    }

    private function checkCanonicalConsistency(): array
    {
        $appUrl   = rtrim(config('app.url'), '/');
        $siteUrl  = $this->baseUrl;
        $gscUrl   = DB::table('gsc_settings')->where('is_active', true)->value('site_url') ?? '';
        $gscUrl   = rtrim($gscUrl, '/');

        $mismatches = [];
        if ($appUrl && $appUrl !== $siteUrl) {
            $mismatches[] = "APP_URL={$appUrl} ≠ site_url={$siteUrl}";
        }
        if ($gscUrl && $gscUrl !== $siteUrl && rtrim($gscUrl, '/') !== $siteUrl) {
            $mismatches[] = "GSC property={$gscUrl} ≠ site_url={$siteUrl}";
        }

        if ($mismatches) {
            return $this->check('canonical_consistency', 'warn',
                'Несоответствие доменов: ' . implode('; ', $mismatches), $siteUrl);
        }
        return $this->check('canonical_consistency', 'pass', 'APP_URL, site_url и GSC property согласованы.', $siteUrl);
    }

    private function checkStructuredData(): array
    {
        // Sample one published product page and check for JSON-LD
        $slug = DB::table('products as p')
            ->join('product_seo_overrides as pso', 'pso.sku', '=', 'p.sku')
            ->where('p.present', 1)
            ->whereNotNull('p.url_slug')
            ->where('pso.status', 'published')
            ->orderByDesc('pso.approved_at')
            ->value('p.url_slug');

        if (!$slug) {
            return $this->check('structured_data', 'warn', 'Нет опубликованных товаров для проверки JSON-LD.', '');
        }

        $url = $this->baseUrl . '/product/' . $slug;
        try {
            $r = Http::timeout(15)->get($url);
            if (!$r->successful()) {
                return $this->check('structured_data', 'warn', "Страница товара недоступна (HTTP {$r->status()}).", $url);
            }
            $body = $r->body();
            if (str_contains($body, '"@type":"Product"') || str_contains($body, '"@type": "Product"')) {
                return $this->check('structured_data', 'pass', 'JSON-LD Product присутствует на странице товара.', $url);
            }
            return $this->check('structured_data', 'warn', 'JSON-LD Product не обнаружен на странице товара.', $url);
        } catch (\Throwable $e) {
            return $this->check('structured_data', 'warn', 'Не удалось проверить JSON-LD: ' . $e->getMessage(), $url);
        }
    }

    private function checkOpenGraph(): array
    {
        $slug = DB::table('products')->where('present', 1)->whereNotNull('url_slug')
            ->orderByDesc('last_imported_at')->value('url_slug');

        if (!$slug) {
            return $this->check('open_graph', 'warn', 'Нет товаров для проверки Open Graph.', '');
        }

        $url = $this->baseUrl . '/product/' . $slug;
        try {
            $r = Http::timeout(15)->get($url);
            if (!$r->successful()) {
                return $this->check('open_graph', 'warn', "Страница товара недоступна (HTTP {$r->status()}).", $url);
            }
            $body = $r->body();
            if (str_contains($body, 'og:title') && str_contains($body, 'og:description')) {
                return $this->check('open_graph', 'pass', 'Open Graph теги (og:title, og:description) присутствуют.', $url);
            }
            return $this->check('open_graph', 'warn', 'Один или несколько Open Graph тегов отсутствуют.', $url);
        } catch (\Throwable $e) {
            return $this->check('open_graph', 'warn', 'Не удалось проверить Open Graph: ' . $e->getMessage(), $url);
        }
    }

    private function checkProductsWithoutCanonical(): array
    {
        $noSlug = DB::table('products')->where('present', 1)->whereNull('url_slug')->count();
        $total  = DB::table('products')->where('present', 1)->count();

        if ($noSlug === 0) {
            return $this->check('url_slugs', 'pass', "Все {$total} активных товаров имеют URL-слаг.", '');
        }

        $pct = $total > 0 ? round($noSlug / $total * 100, 1) : 0;
        return $this->check('url_slugs', 'warn',
            "{$noSlug} из {$total} активных товаров ({$pct}%) без URL-слага — не попадут в sitemap и не будут проиндексированы.", '');
    }

    private function checkSeoCoverage(): array
    {
        $total = DB::table('products')->where('present', 1)->count();
        if ($total === 0) {
            return $this->check('seo_coverage', 'warn', 'Нет активных товаров.', '');
        }

        $withFullSeo = DB::table('product_seo_overrides as pso')
            ->join('products as p', 'p.sku', '=', 'pso.sku')
            ->where('p.present', 1)
            ->where('pso.status', 'published')
            ->whereNotNull('pso.seo_title')->where('pso.seo_title', '!=', '')
            ->whereNotNull('pso.meta_description')->where('pso.meta_description', '!=', '')
            ->whereNotNull('pso.h1')->where('pso.h1', '!=', '')
            ->count();

        $pct = round($withFullSeo / $total * 100, 1);

        if ($pct >= 80) {
            return $this->check('seo_coverage', 'pass', "SEO-покрытие каталога: {$pct}% ({$withFullSeo}/{$total}).", '');
        }
        if ($pct >= 50) {
            return $this->check('seo_coverage', 'warn', "SEO-покрытие каталога: {$pct}% ({$withFullSeo}/{$total}). Рекомендуется запустить первичный пайплайн.", '');
        }
        return $this->check('seo_coverage', 'fail', "SEO-покрытие каталога: {$pct}% ({$withFullSeo}/{$total}). Критически низкое. Запустите первичный пайплайн.", '');
    }

    private function checkSlugCoverage(): array
    {
        $total  = DB::table('products')->where('present', 1)->count();
        $slugs  = DB::table('products')->where('present', 1)->whereNotNull('url_slug')->count();

        if ($total === 0) {
            return $this->check('slug_coverage', 'warn', 'Нет активных товаров.', '');
        }

        $pct = round($slugs / $total * 100, 1);
        if ($pct >= 99) {
            return $this->check('slug_coverage', 'pass', "URL-слаги: {$pct}% товаров ({$slugs}/{$total}).", '');
        }
        return $this->check('slug_coverage', 'warn', "URL-слаги: {$pct}% товаров ({$slugs}/{$total}). {$this->calcMissing($slugs, $total)} без слага.", '');
    }

    private function checkDomainConsistency(): array
    {
        $host    = parse_url($this->baseUrl, PHP_URL_HOST) ?? '';
        $appHost = parse_url(config('app.url'), PHP_URL_HOST) ?? '';

        if ($host && $appHost && strtolower($host) !== strtolower($appHost)) {
            return $this->check('domain_consistency', 'warn',
                "APP_URL host ({$appHost}) отличается от site_url host ({$host}). Canonical и sitemap будут несогласованы.", '');
        }
        return $this->check('domain_consistency', 'pass', "Домен APP_URL и site_url совпадают: {$host}.", '');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function check(string $id, string $status, string $message, string $url): array
    {
        return ['id' => $id, 'status' => $status, 'message' => $message, 'url' => $url, 'checked_at' => now()->toIso8601String()];
    }

    private function buildSummary(array $results): array
    {
        $passed = count(array_filter($results, fn ($r) => $r['status'] === 'pass'));
        $warned = count(array_filter($results, fn ($r) => $r['status'] === 'warn'));
        $failed = count(array_filter($results, fn ($r) => $r['status'] === 'fail'));
        return ['passed' => $passed, 'warned' => $warned, 'failed' => $failed, 'total' => count($results)];
    }

    private function calcMissing(int $have, int $total): int
    {
        return max(0, $total - $have);
    }
}
