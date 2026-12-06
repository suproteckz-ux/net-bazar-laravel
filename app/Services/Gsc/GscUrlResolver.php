<?php

namespace App\Services\Gsc;

use Illuminate\Support\Facades\DB;

/**
 * Maps a GSC page URL to a catalog entity (product, category, page).
 *
 * URL patterns (from routes/web.php + controllers):
 *   /product/{url_slug} → product (ProductController resolves by url_slug first)
 *   /catalog/{slug}     → kaspi category (CatalogController resolves by kaspi_categories.url_slug)
 *   /category/{slug}    → manual category (by slug)
 *   /                   → homepage
 *   other               → unknown
 *
 * Per-lookup errors are non-fatal: a bad URL returns null entity rather than aborting sync.
 */
class GscUrlResolver
{
    public function resolve(string $url): array
    {
        $path = parse_url($url, PHP_URL_PATH) ?? $url;
        $path = rtrim($path, '/');

        if ($path === '' || $path === '/') {
            return ['entity_type' => 'page', 'entity_id' => 'home'];
        }

        // /product/{url_slug} — canonical product URLs use url_slug, not raw SKU
        if (preg_match('#^/product/(.+)$#', $path, $m)) {
            try {
                $sku = DB::table('products')->where('url_slug', $m[1])->value('sku');
                if ($sku) return ['entity_type' => 'product', 'entity_id' => $sku];
            } catch (\Throwable) {}
        }

        // /catalog/{slug} — Kaspi category slug lives in kaspi_categories.url_slug
        if (preg_match('#^/catalog/(.+)$#', $path, $m)) {
            try {
                $id = DB::table('kaspi_categories')->where('url_slug', $m[1])->value('id');
                if ($id) return ['entity_type' => 'category', 'entity_id' => (string) $id];
            } catch (\Throwable) {}
        }

        // /category/{slug} — manual category pages
        if (preg_match('#^/category/(.+)$#', $path, $m)) {
            try {
                $id = DB::table('manual_categories')->where('slug', $m[1])->value('id');
                if ($id) return ['entity_type' => 'manual_category', 'entity_id' => (string) $id];
            } catch (\Throwable) {}
        }

        // Static pages (catalog index, about, contacts, etc.)
        try {
            $stripped = ltrim($path, '/');
            $pageKey  = DB::table('seo_page_settings')->where('page_key', $stripped)->value('page_key');
            if ($pageKey) return ['entity_type' => 'page', 'entity_id' => $pageKey];
        } catch (\Throwable) {}

        return ['entity_type' => null, 'entity_id' => null];
    }
}
