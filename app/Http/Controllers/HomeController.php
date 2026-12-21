<?php

namespace App\Http\Controllers;

use App\Models\HomeTile;
use App\Services\SeoPageService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class HomeController extends Controller
{
    public function index(SeoPageService $seoPages)
    {
        $tiles = HomeTile::with(['manualCategory', 'kaspiCategory'])
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $seo = $seoPages->get('home');

        $tree = app(\App\Services\CategoryTreeService::class)->buildUnifiedTree();
        $shortcuts = [];
        $collect = function ($nodes) use (&$collect, &$shortcuts) {
            foreach ($nodes as $node) {
                if (!$node->children) {
                    continue;
                }
                $shortcuts[$node->node_key] = array_slice($node->children, 0, 4);
                $collect($node->children);
            }
        };
        $collect($tree);

        return view('home', [
            'categoryTree'  => $tree,
            'shortcuts'     => $shortcuts,
            'supplierRoot'  => DB::table('manual_categories as m')
                ->join('supplier_categories as sc', 'sc.manual_category_id', '=', 'm.id')
                ->where('sc.supplier_code', 'io')
                ->whereNull('m.parent_id')
                ->where('m.is_active', true)
                ->select('m.id', 'm.slug', 'm.name', 'm.image_path')
                ->first(),
            'tiles'         => $tiles,
            'benefits'      => config('netbazar.benefits'),
            'seo'           => $seo,
            'productBlocks' => $this->loadProductBlocks($tiles),
        ]);
    }

    private function loadProductBlocks(Collection $tiles): array
    {
        $select = [
            'sp.article', 'p.quantity', 'p.available', 'p.sku', 'p.url_slug',
            'p.name', 'p.brand', 'p.price_kzt',
            'p.source_photos_json', 'p.editorial_photos_json',
            'kc.photos_json as kaspi_photos_json', 'kc.manual_photos_json',
        ];

        $blocks = [];

        // --- Popular: in-stock products with photos, highest price first ---
        $popular = DB::table('products as p')
            ->leftJoin('supplier_products as sp', 'sp.sku', '=', 'p.sku')
            ->leftJoin('kaspi_content as kc', 'kc.sku', '=', 'p.sku')
            ->where('p.present', 1)
            ->where('p.available', 1)
            ->select($select)
            ->orderByRaw(CatalogController::sortSql())
            ->orderByDesc('p.price_kzt')
            ->limit(6)
            ->get();

        if ($popular->isNotEmpty()) {
            $blocks[] = [
                'title'    => 'Популярные товары',
                'link'     => route('catalog.index'),
                'products' => $popular,
            ];
        }

        // --- Category blocks: tiles listed in config, manual_category type only ---
        $blockLabels = config('netbazar.home_product_block_names', []);
        if (empty($blockLabels)) {
            return $blocks;
        }

        $blockSet = array_flip($blockLabels);

        // Preserve order from config
        $tilesByLabel = $tiles
            ->filter(fn ($t) => $t->link_type === 'manual_category'
                && $t->manual_category_id
                && isset($blockSet[$t->label]))
            ->keyBy('label');

        foreach ($blockLabels as $label) {
            $tile = $tilesByLabel->get($label);
            if (! $tile) {
                continue;
            }

            $catUrl = $tile->resolveUrl();
            if (! $catUrl) {
                continue;
            }

            $products = DB::table('products as p')
                ->join('product_manual_categories as pmc', 'pmc.sku', '=', 'p.sku')
                ->leftJoin('supplier_products as sp', 'sp.sku', '=', 'p.sku')
                ->leftJoin('kaspi_content as kc', 'kc.sku', '=', 'p.sku')
                ->where('pmc.manual_category_id', $tile->manual_category_id)
                ->where('p.present', 1)
                ->where('p.available', 1)
                ->select($select)
                ->orderByRaw(CatalogController::sortSql())
                ->orderBy('pmc.sort_order')
                ->orderByDesc('p.price_kzt')
                ->limit(6)
                ->get();

            if ($products->isEmpty()) {
                continue;
            }

            $blocks[] = [
                'title'    => $label,
                'link'     => $catUrl,
                'products' => $products,
            ];
        }

        return $blocks;
    }
}
