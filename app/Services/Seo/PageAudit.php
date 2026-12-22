<?php

namespace App\Services\Seo;

use App\Jobs\CheckSeoPages;
use App\Models\AutopilotSetting;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

final class PageAudit
{
    private function base(): string
    {
        return rtrim(config('app.url'), '/');
    }

    public function start(bool $full): void
    {
        Cache::lock('seo-crawl-start', 60)->block(3, function () use ($full) {
            $id = DB::table('seo_crawls')->where('state', 'running')->where('full', $full)->value('id');
            if (! $id) {
                $id = DB::transaction(function () use ($full) {
                    $paths = app(IndexablePages::class)->paths();
                    $id = DB::table('seo_crawls')->insertGetId(['full' => $full, 'state' => 'running', 'total' => count($paths), 'created_at' => now(), 'updated_at' => now()]);
                    $this->add($id, $this->base().'/robots.txt', 'robots');
                    $this->add($id, $this->base().'/sitemap.xml', 'map');
                    if ($full) {
                        foreach (['/catalog?q=seo', '/catalog?sort=price', '/catalog?page=2'] as $variant) {
                            $this->add($id, $this->base().$variant, 'target');
                        }
                    }
                    $sample = [];
                    $pending = [];
                    foreach ($paths as $path => $kind) {
                        if (! $full && isset($sample[$kind])) {
                            continue;
                        }
                        $sample[$kind] = true;
                        $url = $this->base().$path;
                        $pending[] = ['crawl_id' => $id, 'url' => $url, 'digest' => hash('sha256', $url), 'kind' => $kind, 'state' => 'queued'];
                    }
                    foreach (array_chunk($pending, 100) as $chunk) {
                        DB::table('seo_checks')->insert($chunk);
                    }

                    return $id;
                });
            }
            CheckSeoPages::dispatch($id);
        });
    }

    private function add(int $id, string $url, string $kind): void
    {
        DB::table('seo_checks')->insertOrIgnore(['crawl_id' => $id, 'url' => $url, 'digest' => hash('sha256', $url), 'kind' => $kind, 'state' => 'queued']);
    }

    public function step(int $id): void
    {
        if (Cache::has('seo-http-backoff')) {
            return;
        }
        $lock = Cache::lock('seo-crawl-worker', 180);
        if (! $lock->get()) {
            return;
        }
        try {
            $run = DB::table('seo_crawls')->where('id', $id)->where('state', 'running')->first();
            if (! $run) {
                return;
            }
            $settings = AutopilotSetting::current();
            $q = DB::table('seo_checks')->where('crawl_id', $id);
            $batch = (clone $q)->where('state', 'queued')->orderBy('id')->limit(max(1, min(8, $settings->audit_batch)))->get();
            if ($batch->isEmpty()) {
                $this->finish($run);

                return;
            }
            $retryDelay = 0;
            foreach ($batch as $row) {
                if (RateLimiter::tooManyAttempts('seo-checks', max(1, min(60, $settings->audit_rpm)))) {
                    break;
                }
                RateLimiter::hit('seo-checks', 60);
                [$state,$errors,$facts] = $this->inspect($run, $row);
                if ($state === 'CONNECTION') {
                    $attempt = (json_decode($row->facts ?? '[]', true)['connection_attempts'] ?? 0) + 1;
                    $state = $attempt < 3 ? 'queued' : 'ERROR';
                    $facts = ['connection_attempts' => $attempt];
                    if ($state === 'queued') {
                        $retryDelay = max($retryDelay, $attempt === 1 ? 10 : 30);
                    }
                }
                // A failed URL must actually be checked on retry.
                if (in_array($state, ['SKIPPED', 'INSUFFICIENT_DATA'], true) && $row->issues !== null) {
                    $state = 'ERROR';
                    $errors = array_unique(array_merge(json_decode($row->issues, true) ?: [], $errors));
                }
                DB::table('seo_checks')->where('id', $row->id)->update(['state' => $state, 'issues' => json_encode($errors, JSON_INVALID_UTF8_SUBSTITUTE), 'facts' => json_encode($facts, JSON_INVALID_UTF8_SUBSTITUTE)]);
                if (Cache::has('seo-http-backoff')) {
                    break;
                }
            }
            DB::table('seo_crawls')->where('id', $id)->update(['updated_at' => now()]);
            if (! Cache::has('seo-http-backoff')) {
                if (! (clone $q)->where('state', 'queued')->exists()) {
                    $this->finish($run);

                    return;
                }
                // The minute worker exits on an empty queue. Keep the next batch
                // available in this worker until the configured rate is exhausted.
                $delay = RateLimiter::tooManyAttempts('seo-checks', max(1, min(60, $settings->audit_rpm)))
                    ? max(1, RateLimiter::availableIn('seo-checks')) : 0;
                CheckSeoPages::dispatch($id)->delay(max($delay, $retryDelay));
            }
        } finally {
            $lock->release();
        }
    }

    private function allowed(string $url): bool
    {
        return str_starts_with($url, $this->base().'/') && str_starts_with($url, 'https://')
          && ! preg_match('~[\\\\\x00-\x20]|%2f|%5c|\.\.|%2e~i', $url)
          && preg_match('~^/(?:$|robots\.txt$|sitemap[\w-]*\.xml$|product/|category/|catalog(?:/|$)|about$|delivery-payment$|contacts$|images/|supplier-images/[a-f0-9]{64}$|storage/|search$)~', parse_url($url, PHP_URL_PATH));
    }

    private function inspect($run, $row): array
    {
        $url = $row->url;
        $facts = [];
        $errors = [];
        if (! $this->allowed($url)) {
            return ['SKIPPED', ['Проверьте HTTPS, домен и публичный маршрут вручную'], []];
        }
        try {
            $client = Http::withoutRedirecting()->timeout(6)->connectTimeout(3);
            $res = $row->kind === 'image' ? $client->head($url) : $client->get($url);
            if (in_array($res->status(), [429, 503, 508], true)) {
                Cache::put('seo-http-backoff', true, now()->addMinutes(30));

                return ['ERROR', ['HTTP '.$res->status().' — проверьте нагрузку. Обход приостановлен на 30 минут'], []];
            }
            if ($res->redirect()) {
                $next = (string) UriResolver::resolve(new Uri($url), new Uri($res->header('Location')));
                if ($this->allowed($next)) {
                    $this->add($run->id, $next, 'target');
                }

                return ['WARNING', ['Замените редирект HTTP '.$res->status().' прямой ссылкой на '.$next], ['next' => $next]];
            }
            if ($res->status() !== 200) {
                return ['ERROR', ['HTTP '.$res->status().' — проверьте маршрут и доступность'], []];
            }
            if ($row->kind === 'image') {
                if (! str_starts_with($res->header('Content-Type'), 'image/')) {
                    return ['WARNING', ['Проверьте MIME изображения'], []];
                }

                return ['PASS', [], []];
            }
            if ($row->kind === 'robots') {
                if (! preg_match('/^User-agent:/im', $res->body())) {
                    return ['ERROR', ['Проверьте формат robots.txt'], []];
                }

                return ['PASS', [], ['robots' => $res->body()]];
            }
            if ($row->kind === 'map') {
                $xml = @simplexml_load_string($res->body(), \SimpleXMLElement::class, LIBXML_NONET);
                if (! $xml || ! in_array($xml->getName(), ['sitemapindex', 'urlset'])) {
                    return ['ERROR', ['Исправьте XML Sitemap'], []];
                }
                $locations = [];
                foreach ($xml->children() as $node) {
                    $loc = trim((string) $node->loc);
                    if (! $this->allowed($loc)) {
                        $errors[] = 'Проверьте URL Sitemap '.$loc;
                    } elseif ($xml->getName() === 'sitemapindex') {
                        $this->add($run->id, $loc, 'map');
                    } else {
                        $locations[] = $loc;
                    }
                }
                if (! $xml->count()) {
                    $errors[] = 'Проверьте пустую карту';
                }

                return [$errors ? 'WARNING' : 'PASS', $errors, ['locations' => $locations]];
            }
            $dom = new \DOMDocument;
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$res->body(), LIBXML_NONET);
            $xp = new \DOMXPath($dom);
            $text = fn ($expr) => trim($xp->evaluate('string('.$expr.')'));
            $facts = ['title' => $text('//title'), 'description' => $text('//meta[@name="description"]/@content'), 'h1' => $text('//h1'), 'canonical' => $text('//link[@rel="canonical"]/@href')];
            foreach ($facts as $field => $value) {
                if ($value === '' || SeoGenerationService::hasBrokenText($value)) {
                    $errors[] = 'Проверьте поле '.$field;
                }
            }
            if ($xp->query('//h1')->length > 1) {
                $errors[] = 'Оставьте один H1';
            }
            $blocked = preg_match('/noindex|\bnone\b/i', $text('//meta[@name="robots"]/@content').' '.$res->header('X-Robots-Tag'));
            $filter = str_contains($url, '?') || str_ends_with($url, '/search');
            if ($blocked && ! $filter) {
                $errors[] = 'Сверьте noindex с Sitemap';
            }
            if (! $blocked && $filter && ! preg_match('/[?&]page=\d+/', $url)) {
                $errors[] = 'Проверьте индексацию фильтра или поиска';
            }
            if (str_contains($url, '?page=') && $facts['canonical'] !== $url) {
                $errors[] = 'Сверьте адрес и canonical пагинации';
            }
            if ($facts['canonical'] !== $url && ! $filter) {
                $errors[] = 'Исправьте canonical на '.$url;
            }
            if (in_array($row->kind, ['category', 'manual_category']) && ! $text('//*[contains(@class,"nb-seo-text")]')) {
                $errors[] = 'Проверьте SEO-текст категории';
            }
            if ($run->full && $row->kind !== 'target') {
                $pending = [];
                foreach ($xp->query('//a/@href|//link[@rel="canonical"]/@href|//img/@src') as $attr) {
                    $ref = trim($attr->value);
                    if ($ref === '') {
                        $errors[] = 'Заполните пустую ссылку';

                        continue;
                    }
                    if (str_starts_with($ref, '#')) {
                        continue;
                    }
                    $dest = (string) UriResolver::resolve(new Uri($url), new Uri($ref))->withFragment('');
                    if (! $this->allowed($dest)) {
                        if ($attr->name === 'src' && $row->kind === 'product') {
                            $errors[] = 'Проверьте вручную недоступный для аудита источник изображения';
                        }

                        continue;
                    }
                    if (str_contains($dest, '?') && ! preg_match('~\?page=[0-9]{1,3}$~', $dest)) {
                        continue;
                    }
                    $pending[$dest] = ['crawl_id' => $run->id, 'url' => $dest, 'digest' => hash('sha256', $dest), 'kind' => $attr->name === 'src' ? 'image' : 'target', 'state' => 'queued'];
                }
                foreach (array_chunk(array_values($pending), 100) as $chunk) {
                    DB::table('seo_checks')->insertOrIgnore($chunk);
                }
            }
            if (in_array($row->kind, ['category', 'manual_category'])) {
                $content = $text('//*[contains(@class,"nb-seo-text")]');
                $manual = $row->kind === 'manual_category';
                $category = DB::table($manual ? 'manual_categories' : 'kaspi_categories')->where($manual ? 'slug' : 'url_slug', basename($url))->first(['id', 'name']);
                if ($category) {
                    $products = CategoryScope::products($manual, CategoryScope::ids($manual, $category->id));
                    if ($products->count() <= 1 && preg_match('/широк\w* ассортимент|разнообраз\w* модел/iu', $content)) {
                        $errors[] = 'Сопоставьте заявление об ассортименте с количеством товаров';
                    }
                    if (mb_stripos($category->name, 'антикор') !== false && $products->where('p.name', 'like', '%смазк%')->exists()) {
                        $errors[] = 'Сверьте назначение смазок с категорией антикоров';
                    }
                }
            }
            if ($row->kind === 'product' && $xp->query('//main//img[not(normalize-space(@alt))]')->length) {
                $errors[] = 'Проверьте alt изображений товара';
            }
            $slug = basename($url);
            $published = match ($row->kind) {
                'product' => DB::table('products as p')->join('product_seo_overrides as o', 'o.sku', '=', 'p.sku')->where('p.url_slug', $slug)->where('o.status', 'published')->select('o.seo_title as title', 'o.meta_description as description', 'o.h1')->first(),
                'manual_category' => DB::table('manual_categories')->where('slug', $slug)->where('seo_status', 'published')->select('seo_title as title', 'seo_description as description', 'h1', 'description as seo_text')->first(),
                'category' => DB::table('kaspi_categories as k')->join('kaspi_category_overrides as o', 'o.category_id', '=', 'k.id')->where('k.url_slug', $slug)->where('o.seo_status', 'published')->select('o.seo_title as title', 'o.meta_description as description', 'o.h1', 'o.seo_text')->first(),
                default => null,
            };
            $normalize = fn ($s) => trim(preg_replace('/\s+/u', ' ', $s));
            foreach ((array) $published as $field => $value) {
                $actual = $field === 'seo_text' ? $text('//*[contains(@class,"nb-seo-text")]') : $facts[$field];
                if (filled($value) && $normalize($actual) !== $normalize($value)) {
                    $errors[] = 'Сверьте опубликованное поле с HTML: '.$field;
                }
            }
            if (! $published && in_array($row->kind, ['category', 'manual_category', 'product'])) {
                $errors[] = 'Проверьте статус публикации SEO';
            }
            $types = [];
            $offers = [];
            $walk = function ($node) use (&$walk, &$types, &$offers) {
                if (! is_array($node)) {
                    return;
                }
                foreach ((array) ($node['@type'] ?? []) as $type) {
                    $types[] = $type;
                    if ($type === 'Offer') {
                        $offers[] = $node;
                    }
                }
                foreach ($node as $value) {
                    if (is_array($value)) {
                        $walk($value);
                    }
                }
            };
            foreach ($xp->query('//script[@type="application/ld+json"]') as $tag) {
                $json = json_decode($tag->textContent, true);
                if (! is_array($json)) {
                    $errors[] = 'Исправьте синтаксис JSON-LD';
                } else {
                    $walk($json);
                    if (($json['@type'] ?? null) === 'Product') {
                        if (empty($json['image'])) {
                            $errors[] = 'Проверьте изображения в Product';
                        }
                        if (isset($json['url']) && $json['url'] !== $url) {
                            $errors[] = 'Проверьте URL Product';
                        }
                        if (isset($json['aggregateRating']) || isset($json['review'])) {
                            $errors[] = 'Проверьте источник рейтинга и отзывов';
                        }
                    }
                }
            }
            $required = match ($row->kind) {
                'product' => ['Product', 'Offer', 'BreadcrumbList'],'category','manual_category' => ['CollectionPage', 'BreadcrumbList'],default => $url === $this->base().'/' ? ['Organization'] : []
            };
            foreach (array_diff($required, $types) as $type) {
                $errors[] = 'Проверьте наличие JSON-LD '.$type;
            }
            if (array_intersect(['AggregateRating', 'Review'], $types)) {
                $errors[] = 'Подтвердите источник отзывов или рейтинга';
            }
            if ($row->kind === 'product') {
                $p = DB::table('products as p')->leftJoin('stock_pp3 as st', 'st.sku', '=', 'p.sku')->where('p.url_slug', basename($url))->first(['p.price_kzt', 'p.available', 'p.brand', 'st.state']);
                if ($p && strtolower($p->brand ?? '') === 'no brand') {
                    $errors[] = 'Сверьте бренд с поставщиком';
                }
                foreach ($offers as $offer) {
                    if (($offer['priceCurrency'] ?? '') !== 'KZT' || ($p && (float) ($offer['price'] ?? -1) != (float) $p->price_kzt)) {
                        $errors[] = 'Сверьте цену Offer и валюту KZT';
                    }
                    $expected = match ($p->state ?? null) {
                        'preorder' => 'PreOrder','in_stock' => 'InStock','out_of_stock' => 'OutOfStock',default => ($p->available ?? false) ? 'InStock' : 'OutOfStock'
                    };
                    if ($p && basename($offer['availability'] ?? '') !== $expected) {
                        $errors[] = 'Сверьте наличие Offer с товаром';
                    }
                    if (($offer['url'] ?? '') !== $url) {
                        $errors[] = 'Сверьте ссылку Offer';
                    }
                }
            }

            return [$errors ? 'WARNING' : 'PASS', array_unique($errors), $facts];
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            return ['CONNECTION', ['Ошибка соединения (ConnectionException)'], []];
        } catch (\Throwable $e) {
            return ['ERROR', ['Проверьте загрузку и разбор страницы ('.class_basename($e).')'], []];
        }
    }

    private function finish(object $run): void
    {
        $links = [];
        $maps = [];
        $titles = [];
        $descs = [];
        $robots = '';
        $q = DB::table('seo_checks')->where('crawl_id', $run->id);
        $warnings = [];
        $warn = function ($row, $message) use (&$warnings) {
            $warnings[$row->url][] = $message;
        };
        $rows = [];
        foreach ((clone $q)->select('id', 'url', 'facts', 'state', 'kind')->lazyById(250) as $row) {
            $url = $row->url;
            $facts = json_decode($row->facts ?? '[]', true);
            unset($row->facts);
            $rows[$url] = $row;
            if (isset($facts['robots'])) {
                $robots = $facts['robots'];
            }
            foreach ($facts['locations'] ?? [] as $loc) {
                if (isset($maps[$loc])) {
                    $warn($row, 'Удалите дубль из карты '.$loc);
                }
                $maps[$loc] = true;
            }
            if (isset($facts['next'])) {
                $links[$url] = $facts['next'];
            }
            if (! empty($facts['title'])) {
                $titles[$facts['title']][] = $url;
            }
            if (! empty($facts['description'])) {
                $descs[$facts['description']][] = $url;
            }
        }
        foreach ([$titles, $descs] as $i => $groups) {
            foreach ($groups as $urls) {
                if (count($urls) > 1) {
                    foreach ($urls as $url) {
                        $warn($rows[$url], 'Сравните '.($i ? 'Description' : 'Title').' с '.($url === $urls[0] ? $urls[1] : $urls[0]));
                    }
                }
            }
        }
        foreach ($links as $url => $next) {
            $seen = [$url => true];
            while (isset($links[$next]) && ! isset($seen[$next])) {
                $seen[$next] = true;
                $next = $links[$next];
            }
            if (isset($seen[$next])) {
                $warn($rows[$url], 'Устраните цикл редиректов');
            } elseif (count($seen) > 1) {
                $warn($rows[$url], 'Сократите цепочку редиректов');
            }
        }
        $paths = app(IndexablePages::class)->paths();
        $root = $rows[$this->base().'/sitemap.xml'];
        foreach ($maps as $loc => $_) {
            $path = parse_url($loc, PHP_URL_PATH);
            if (! isset($paths[$path])) {
                $warn($root, 'Сверьте устаревший URL '.$loc);
            }
            if (preg_match('~-\d+$~', $path) && isset($paths[preg_replace('~-\d+$~', '', $path)])) {
                $warn($root, 'Проверьте возможный дубль slug '.$loc);
            }
        }
        preg_match_all('/^Disallow:\s*(\/\S*)/mi', $robots, $rules);
        foreach ($paths as $path => $kind) {
            $url = $this->base().$path;
            // A full run may span a catalog release. Its sitemap snapshot
            // cannot attest to pages first made public after the run started.
            if ($run->full && ($rows[$url]->kind ?? null) !== $kind) {
                continue;
            }
            if (! isset($maps[$url])) {
                $warn($root, 'Проверьте отсутствие в Sitemap '.$url);
            }
            if (isset($rows[$url])) {
                foreach ($rules[1] as $prefix) {
                    if (str_starts_with($path, $prefix)) {
                        $warn($rows[$url], 'Сверьте правило robots.txt '.$prefix);
                    }
                }
            }
        }
        foreach (array_chunk(array_keys($warnings), 250) as $urls) {
            $ids = array_map(fn ($url) => $rows[$url]->id, $urls);
            foreach ((clone $q)->whereIn('id', $ids)->get() as $row) {
                $issues = array_unique(array_merge(json_decode($row->issues ?? '[]', true) ?: [], $warnings[$row->url]));
                DB::table('seo_checks')->where('id', $row->id)->update(['issues' => json_encode(array_values($issues), JSON_UNESCAPED_UNICODE), 'state' => $row->state === 'PASS' ? 'WARNING' : $row->state]);
            }
        }
        DB::table('seo_crawls')->where('id', $run->id)->update(['state' => 'completed', 'updated_at' => now()]);
    }
}
