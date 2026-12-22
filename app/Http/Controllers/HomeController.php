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

        $supplierRoot = DB::table('manual_categories as m')
            ->join('supplier_categories as sc', 'sc.manual_category_id', '=', 'm.id')
            ->where('sc.supplier_code', 'io')
            ->whereNull('m.parent_id')
            ->where('m.is_active', true)
            ->select('m.id', 'm.slug', 'm.name', 'm.image_path')
            ->first();

        // Suppress supplierRoot tile if a HomeTile already links to the same category
        $tileManualIds = $tiles->pluck('manual_category_id')->filter()->all();
        $showSupplierRoot = $supplierRoot && ! in_array($supplierRoot->id, $tileManualIds);

        return view('home', [
            'categoryTree'  => $tree,
            'shortcuts'     => $shortcuts,
            'supplierRoot'  => $showSupplierRoot ? $supplierRoot : null,
            'tiles'         => $tiles,
            'benefits'      => config('netbazar.benefits'),
            'seo'           => $seo,
            'productBlocks' => $this->loadProductBlocks($tiles),
            'brandBlock'    => $this->loadBrandsBlock(),
        ]);
    }

    private function loadProductBlocks(Collection $tiles): array
    {
        $hasPhoto = "(
            (p.editorial_photos_json IS NOT NULL AND p.editorial_photos_json NOT IN ('', '[]', 'null'))
            OR (kc.manual_photos_json IS NOT NULL AND kc.manual_photos_json NOT IN ('', '[]', 'null'))
            OR (kc.photos_json IS NOT NULL AND kc.photos_json NOT IN ('', '[]', 'null'))
            OR (p.source_photos_json IS NOT NULL AND p.source_photos_json NOT IN ('', '[]', 'null'))
        )";

        $select = [
            DB::raw("case when sp.supplier_code='io' then sp.article end as article"), 'p.quantity', 'p.available', 'p.sku', 'p.url_slug',
            'p.name', 'p.brand', 'p.price_kzt',
            'p.source_photos_json', 'p.editorial_photos_json',
            'kc.photos_json as kaspi_photos_json', 'kc.manual_photos_json',
        ];

        $blocks = [];

        // Рекомендуемые товары: managed via a configured manual_category ID
        $featuredId = (int) config('netbazar.home_featured_category_id');
        if ($featuredId > 0) {
            $featuredTile = $tiles->firstWhere('manual_category_id', $featuredId);
            $featured = DB::table('products as p')
                ->join('product_manual_categories as pmc', 'pmc.sku', '=', 'p.sku')
                ->leftJoin('supplier_products as sp', 'sp.sku', '=', 'p.sku')
                ->leftJoin('kaspi_content as kc', 'kc.sku', '=', 'p.sku')
                ->where('pmc.manual_category_id', $featuredId)
                ->where('p.present', 1)->where('p.available', 1)
                ->whereRaw($hasPhoto)
                ->select($select)
                ->orderByRaw(CatalogController::sortSql())
                ->orderBy('pmc.sort_order')
                ->limit(4)->get();

            if ($featured->isNotEmpty()) {
                $blocks[] = [
                    'title'    => 'Рекомендуемые товары',
                    'link'     => $featuredTile?->resolveUrl() ?? route('catalog.index'),
                    'products' => $featured,
                ];
            }
        }

        // Category blocks — both manual_category and kaspi_category tiles supported
        $blockCategoryIds = config('netbazar.home_product_block_category_ids', []);

        $activeTiles = $tiles->filter(fn ($t) =>
            in_array($t->link_type, ['manual_category', 'kaspi_category']) &&
            ($t->manual_category_id || $t->kaspi_category_id) &&
            ! ($featuredId > 0 && (int) $t->manual_category_id === $featuredId) &&
            (empty($blockCategoryIds) || in_array($t->manual_category_id ?? $t->kaspi_category_id, $blockCategoryIds))
        );

        foreach ($activeTiles as $tile) {
            $catUrl = $tile->resolveUrl();
            if (! $catUrl) {
                continue;
            }

            if ($tile->link_type === 'manual_category') {
                $products = DB::table('products as p')
                    ->join('product_manual_categories as pmc', 'pmc.sku', '=', 'p.sku')
                    ->leftJoin('supplier_products as sp', 'sp.sku', '=', 'p.sku')
                    ->leftJoin('kaspi_content as kc', 'kc.sku', '=', 'p.sku')
                    ->where('pmc.manual_category_id', $tile->manual_category_id)
                    ->where('p.present', 1)->where('p.available', 1)
                    ->whereRaw($hasPhoto)
                    ->select($select)
                    ->orderByRaw(CatalogController::sortSql())
                    ->orderBy('pmc.sort_order')->orderByDesc('p.price_kzt')
                    ->limit(4)->get();
            } else {
                $catIds = $this->kaspiDescendants($tile->kaspi_category_id);
                $products = DB::table('products as p')
                    ->join('product_kaspi_categories as pkc', 'pkc.sku', '=', 'p.sku')
                    ->leftJoin('supplier_products as sp', 'sp.sku', '=', 'p.sku')
                    ->leftJoin('kaspi_content as kc', 'kc.sku', '=', 'p.sku')
                    ->whereIn('pkc.category_id', $catIds)
                    ->where('p.present', 1)->where('p.available', 1)
                    ->whereRaw($hasPhoto)
                    ->select($select)
                    ->orderByRaw(CatalogController::sortSql())
                    ->orderByDesc('p.price_kzt')
                    ->limit(4)->get();
            }

            if ($products->isEmpty()) {
                continue;
            }

            $blocks[] = [
                'title'    => $tile->label,
                'link'     => $catUrl,
                'products' => $products,
            ];
        }

        return $blocks;
    }

    private function loadBrandsBlock(): array
    {
        return DB::table('products')
            ->where('present', 1)->where('available', 1)
            ->whereNotNull('brand')->where('brand', '!=', '')
            ->where('brand', '!=', 'No Brand')
            ->selectRaw('brand, COUNT(*) as cnt')
            ->groupBy('brand')
            ->orderByDesc('cnt')
            ->limit(16)
            ->pluck('cnt', 'brand')
            ->toArray();
    }

    private function kaspiDescendants(string $rootId): array
    {
        $all = [$rootId];
        $queue = [$rootId];
        for ($depth = 0; $depth < 3 && ! empty($queue); $depth++) {
            $children = DB::table('kaspi_categories')
                ->whereIn('parent_id', $queue)
                ->pluck('id')
                ->toArray();
            if (empty($children)) {
                break;
            }
            $all = array_merge($all, $children);
            $queue = $children;
        }
        return $all;
    }
}
