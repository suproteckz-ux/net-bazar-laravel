<?php

namespace App\Services\Gsc;

use Illuminate\Support\Facades\DB;

/**
 * Maps a GSC page URL to a catalog entity (product, category, page).
 *
 * URL patterns handled (in priority order):
 *   /product/{url_slug}       → product (by url_slug)
 *   /product/{sku}            → product (SKU fallback when url_slug not set)
 *   /catalog/{slug}           → kaspi category (by kaspi_categories.url_slug)
 *   /category/{slug}          → manual category (by slug)
 *   /p{satu_id}-{slug}.html   → product (via satu_product_redirects → products.sku)
 *   Static pages              → page (via seo_page_settings.page_key)
 *   / (home)                  → page:home
 *   Other                     → entity_type:null (not actionable by autopilot)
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

        // /product/{url_slug_or_sku}
        // Primary: url_slug lookup (canonical for products with generated slugs).
        // Fallback: direct SKU match — but ONLY when the product has no url_slug yet.
        //   Rationale: products without url_slug are accessed as /product/{sku} in production
        //   (see SatuRedirectController: $dest = $product->url_slug ?? $product->sku).
        //   For products WITH a url_slug, /product/{raw_sku} is never the canonical URL.
        if (preg_match('#^/product/(.+)$#', $path, $m)) {
            try {
                $val = $m[1];
                $sku = DB::table('products')->where('url_slug', $val)->value('sku');
                if (!$sku) {
                    $sku = DB::table('products')
                        ->where('sku', $val)
                        ->whereNull('url_slug')
                        ->value('sku');
                }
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

        // /p{satuId}-{slug}.html — legacy Satu.kz product URLs; resolve via satu_product_redirects
        if (preg_match('#^/p(\d+)-[a-z0-9_-]+\.html$#i', $path, $m)) {
            try {
                $sku = DB::table('satu_product_redirects')
                    ->where('satu_id', (int) $m[1])
                    ->value('sku');
                if ($sku) return ['entity_type' => 'product', 'entity_id' => $sku];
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
