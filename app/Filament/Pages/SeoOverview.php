<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;

class SeoOverview extends Page
{
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-chart-bar';
    protected static ?string $navigationLabel = 'SEO Обзор';
    protected static ?int    $navigationSort  = 1;
    protected string  $view                   = 'filament.pages.seo-overview';

    public function getTitle(): string
    {
        return 'SEO Обзор';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    public function getViewData(): array
    {
        // These stats are computed with safe queries that return 0 if the table doesn't exist yet
        try {
            $totalActive = DB::table('products')->where('present', 1)->count();

            $withOverride = DB::table('product_seo_overrides as s')
                ->join('products as p', 'p.sku', '=', 's.sku')
                ->where('p.present', 1)
                ->count();

            $withTitle = DB::table('product_seo_overrides as s')
                ->join('products as p', 'p.sku', '=', 's.sku')
                ->where('p.present', 1)
                ->whereNotNull('s.seo_title')
                ->where('s.seo_title', '!=', '')
                ->count();

            $withDescription = DB::table('product_seo_overrides as s')
                ->join('products as p', 'p.sku', '=', 's.sku')
                ->where('p.present', 1)
                ->whereNotNull('s.meta_description')
                ->where('s.meta_description', '!=', '')
                ->count();

            $withH1 = DB::table('product_seo_overrides as s')
                ->join('products as p', 'p.sku', '=', 's.sku')
                ->where('p.present', 1)
                ->whereNotNull('s.h1')
                ->where('s.h1', '!=', '')
                ->count();

            $complete = DB::table('product_seo_overrides as s')
                ->join('products as p', 'p.sku', '=', 's.sku')
                ->where('p.present', 1)
                ->whereNotNull('s.seo_title')->where('s.seo_title', '!=', '')
                ->whereNotNull('s.meta_description')->where('s.meta_description', '!=', '')
                ->whereNotNull('s.h1')->where('s.h1', '!=', '')
                ->count();

            $noSeo = $totalActive - $withOverride;
            $partial = $withOverride - $complete;

            $withEditorialDesc = DB::table('products')
                ->where('present', 1)
                ->whereNotNull('editorial_description')
                ->where('editorial_description', '!=', '')
                ->count();

            $kaspiCatTotal = DB::table('kaspi_category_overrides')->count();
            $kaspiCatWithSeo = DB::table('kaspi_category_overrides')
                ->whereNotNull('seo_title')
                ->where('seo_title', '!=', '')
                ->count();

            $manualCatTotal = DB::table('manual_categories')->count();
            $manualCatWithSeo = DB::table('manual_categories')
                ->whereNotNull('seo_title')
                ->where('seo_title', '!=', '')
                ->count();

            $sitemapProductCount = DB::table('products')
                ->where('present', 1)
                ->whereNotNull('url_slug')
                ->where('url_slug', '!=', '')
                ->count();

            $noSlug = DB::table('products')
                ->where('present', 1)
                ->where(function ($q) {
                    $q->whereNull('url_slug')->orWhere('url_slug', '');
                })
                ->count();

            $aiDrafts = DB::table('product_seo_overrides')
                ->where('ai_generated', true)
                ->where('status', 'draft')
                ->count();

        } catch (\Throwable) {
            $totalActive = $withOverride = $withTitle = $withDescription = $withH1 = 0;
            $complete = $noSeo = $partial = $withEditorialDesc = 0;
            $kaspiCatTotal = $kaspiCatWithSeo = $manualCatTotal = $manualCatWithSeo = 0;
            $sitemapProductCount = $noSlug = $aiDrafts = 0;
        }

        return [
            'stats' => [
                'total_active'          => $totalActive,
                'with_seo_override'     => $withOverride,
                'seo_complete'          => $complete,
                'seo_partial'           => $partial,
                'no_seo'                => $noSeo,
                'ai_drafts'             => $aiDrafts,
                'with_title'            => $withTitle,
                'with_description'      => $withDescription,
                'with_h1'               => $withH1,
                'with_editorial_desc'   => $withEditorialDesc,
                'kaspi_cat_total'       => $kaspiCatTotal,
                'kaspi_cat_with_seo'    => $kaspiCatWithSeo,
                'manual_cat_total'      => $manualCatTotal,
                'manual_cat_with_seo'   => $manualCatWithSeo,
                'sitemap_product_count' => $sitemapProductCount,
                'no_slug'               => $noSlug,
            ],
        ];
    }
}
