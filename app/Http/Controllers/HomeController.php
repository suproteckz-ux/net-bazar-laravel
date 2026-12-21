<?php

namespace App\Http\Controllers;

use App\Models\HomeTile;
use App\Services\SeoPageService;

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
            'categoryTree' => $tree,
            'shortcuts' => $shortcuts,
            'supplierRoot' => \Illuminate\Support\Facades\DB::table('manual_categories as m')->join('supplier_categories as sc','sc.manual_category_id','=','m.id')->where('sc.supplier_code','io')->whereNull('m.parent_id')->where('m.is_active',true)->select('m.id','m.slug','m.name','m.image_path')->first(),
            'tiles'     => $tiles,
            'benefits'  => config('netbazar.benefits'),
            'seo'       => $seo,
        ]);
    }
}
