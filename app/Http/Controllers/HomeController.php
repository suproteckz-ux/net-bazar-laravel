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

        return view('home', [
            'supplierRoot' => \Illuminate\Support\Facades\DB::table('manual_categories as m')->join('supplier_categories as sc','sc.manual_category_id','=','m.id')->where('sc.supplier_code','io')->whereNull('m.parent_id')->where('m.is_active',true)->select('m.slug','m.name')->first(),
            'tiles'     => $tiles,
            'benefits'  => config('netbazar.benefits'),
            'heroImage' => '/images/home/hero.png',
            'seo'       => $seo,
        ]);
    }
}
