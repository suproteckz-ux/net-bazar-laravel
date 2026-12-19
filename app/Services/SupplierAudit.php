<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class SupplierAudit
{
    public static function report(): array
    {
        $links = DB::table('product_manual_categories as x')->join('supplier_categories as c', 'c.manual_category_id', '=', 'x.manual_category_id')->where('c.supplier_code', 'io')->get(['x.sku', 'c.external_category_id'])->groupBy('sku');
        $products = DB::table('supplier_products as sp')->join('products as p', 'p.sku', '=', 'sp.sku')
            ->join('stock_pp3 as s', 's.sku', '=', 'p.sku')->where('sp.supplier_code', 'io')
            ->get(['sp.external_product_id', 'sp.revision', 'sp.indexable', 'p.source', 'p.present', 'p.exclude_from_feed_sync', 'p.sku', 'p.name', 'p.brand', 'sp.article', 'p.price_kzt', 'p.quantity', 'p.available', 's.state', 's.quantity as stock', 's.preorder_days', 'sp.delivery_min_days', 'sp.delivery_max_days', 'sp.description', 'sp.attributes', 'sp.media', 'p.url_slug']);
        foreach ($products as $p) {
            $p->groups = $links->get($p->sku, collect())->pluck('external_category_id');
            $p->description_hash = hash('sha256', $p->description);
            unset($p->description);
            $p->attributes = json_decode($p->attributes, true);
            $p->media = json_decode($p->media, true);
        }
        $categories = DB::table('supplier_categories as sc')->join('manual_categories as c', 'c.id', '=', 'sc.manual_category_id')->where('sc.supplier_code', 'io')
            ->get(['sc.external_category_id', 'sc.revision', 'sc.indexable', 'c.id', 'c.name', 'c.is_active', 'c.slug', 'c.parent_id']);

        return ['products' => $products, 'categories' => $categories,
            'queue' => DB::table('kaspi_work_queue')->whereIn('sku', $products->pluck('sku'))->count(),
            'media' => DB::table('supplier_media')->pluck('sha256'),
            'links' => DB::table('supplier_product_media')->whereIn('sku', $products->pluck('sku'))->count()];
    }
}
