<?php

namespace App\Http\Controllers;

use App\Services\SeoPageService;

class InfoController extends Controller
{
    public function __construct(private SeoPageService $seoPages) {}

    public function about()
    {
        return view('info.about', ['seo' => $this->seoPages->get('about')]);
    }

    public function contacts()
    {
        return view('info.contacts', ['seo' => $this->seoPages->get('contacts')]);
    }

    public function delivery()
    {
        return view('info.delivery', ['seo' => $this->seoPages->get('delivery')]);
    }
}
