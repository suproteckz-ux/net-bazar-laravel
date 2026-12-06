<?php

namespace App\Services\Gsc;

use Illuminate\Support\Facades\DB;

/**
 * Maps a GSC page URL to a catalog entity (product, category, page).
 *
 * URL patterns (from routes/web.php):
 *   /product/{sku}   → product (by SKU)
 *   /catalog/{slug}  → kaspi category (by seo_slug)
 *   /category/{slug} → manual category (by slug)
 *   /                → homepage
 *   other            → unknown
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

        // /product/{sku}
        if (preg_match('#^/product/(.+)$#', $path, $m)) {
            $sku = DB::table('products')->where('sku', $m[1])->value('sku');
            if ($sku) return ['entity_type' => 'product', 'entity_id' => $sku];
        }

        // /catalog/{slug} — Kaspi category pages
        if (preg_match('#^/catalog/(.+)$#', $path, $m)) {
            $id = DB::table('kaspi_category_overrides')->where('seo_slug', $m[1])->value('category_id');
            if ($id) return ['entity_type' => 'category', 'entity_id' => $id];
        }

        // /category/{slug} — manual category pages
        if (preg_match('#^/category/(.+)$#', $path, $m)) {
            $id = DB::table('manual_categories')->where('slug', $m[1])->value('id');
            if ($id) return ['entity_type' => 'manual_category', 'entity_id' => (string) $id];
        }

        // Static pages (catalog index, about, contacts, etc.)
        $stripped = ltrim($path, '/');
        $pageKey = DB::table('seo_page_settings')
            ->where('page_key', $stripped)
            ->value('page_key');
        if ($pageKey) return ['entity_type' => 'page', 'entity_id' => $pageKey];

        return ['entity_type' => null, 'entity_id' => null];
    }
}
