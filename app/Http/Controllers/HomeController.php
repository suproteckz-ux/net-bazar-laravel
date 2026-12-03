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
            'tiles'     => $tiles,
            'benefits'  => config('netbazar.benefits'),
            'heroImage' => '/images/home/hero.png',
            'seo'       => $seo,
        ]);
    }
}
