<?php

namespace App\Filament\Widgets;

use App\Models\AiUsageLog;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;

class SeoStatsWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 1;
    protected static bool $isLazy = false;
    protected ?string $pollingInterval = null;
    protected int | string | array $columnSpan = 'full';

    protected function getStats(): array
    {
        try {
            $totalActive = DB::table('products')->where('present', 1)->count();

            $withOverride = DB::table('product_seo_overrides as s')
                ->join('products as p', 'p.sku', '=', 's.sku')
                ->where('p.present', 1)
                ->count();

            $complete = DB::table('product_seo_overrides as s')
                ->join('products as p', 'p.sku', '=', 's.sku')
                ->where('p.present', 1)
                ->whereNotNull('s.seo_title')->where('s.seo_title', '!=', '')
                ->whereNotNull('s.meta_description')->where('s.meta_description', '!=', '')
                ->whereNotNull('s.h1')->where('s.h1', '!=', '')
                ->count();

            $partial  = $withOverride - $complete;
            $autoOnly = $totalActive - $withOverride;

            $aiDrafts = DB::table('product_seo_overrides')
                ->where('ai_generated', true)->where('status', 'draft')->count();

            $pendingApproval = DB::table('product_seo_overrides')
                ->where('status', 'pending_approval')->count();

            // Join products to exclude overrides for inactive/removed products;
            // without the join the count exceeded active catalog size (BUG-03).
            $published = DB::table('product_seo_overrides as s')
                ->join('products as p', 'p.sku', '=', 's.sku')
                ->where('p.present', 1)
                ->where('s.status', 'published')
                ->count();

            $withEditorialDesc = DB::table('products')
                ->where('present', 1)
                ->whereNotNull('editorial_description')
                ->where('editorial_description', '!=', '')
                ->count();

            // Category stats — count ALL categories, not just those with SEO overrides
            $kaspiCatTotal = DB::table('kaspi_categories')->count();

            $kaspiCatPublished = DB::table('kaspi_category_overrides')
                ->where('seo_status', 'published')
                ->count();

            $kaspiCatFull = DB::table('kaspi_category_overrides')
                ->whereNotNull('seo_title')->where('seo_title', '!=', '')
                ->whereNotNull('meta_description')->where('meta_description', '!=', '')
                ->whereNotNull('h1')->where('h1', '!=', '')
                ->whereNotNull('seo_text')->where('seo_text', '!=', '')
                ->count();

            $kaspiCatPartial = DB::table('kaspi_category_overrides')
                ->where(fn ($q) =>
                    $q->whereNotNull('seo_title')->where('seo_title', '!=', '')
                )
                ->where(fn ($q) =>
                    $q->whereNull('meta_description')->orWhere('meta_description', '')
                      ->orWhereNull('h1')->orWhere('h1', '')
                      ->orWhereNull('seo_text')->orWhere('seo_text', '')
                )
                ->count();

            $kaspiCatNone = $kaspiCatTotal - DB::table('kaspi_category_overrides')
                ->whereNotNull('seo_title')->where('seo_title', '!=', '')
                ->count();

            $kaspiCatDrafts = DB::table('kaspi_category_overrides')
                ->whereNotNull('draft_seo_title')->where('draft_seo_title', '!=', '')
                ->count();

            $kaspiCatBlocking = DB::table('kaspi_category_overrides')
                ->where('has_blocking_warnings', true)
                ->count();

            $manualCatTotal = DB::table('manual_categories')->count();
            $manualCatActive = DB::table('manual_categories')->where('is_active', true)->count();

            // Three mutually exclusive, exhaustive buckets for active manual categories (D10/NB-SEO-09):
            // published + partial + none = manualCatActive (no gaps, no overlaps).
            // "partial" = has live seo_title but seo_status != 'published' (e.g. old published
            //   data where status was later reset to 'draft' — covers D15/Кресла с подголовником).
            // "none"    = no live seo_title at all.
            $manualCatPublished = DB::table('manual_categories')
                ->where('is_active', true)
                ->where('seo_status', 'published')
                ->count();

            $manualCatPartial = DB::table('manual_categories')
                ->where('is_active', true)
                ->whereNotNull('seo_title')->where('seo_title', '!=', '')
                ->where(fn ($q) => $q->where('seo_status', '!=', 'published')->orWhereNull('seo_status'))
                ->count();

            $manualCatNone = DB::table('manual_categories')
                ->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('seo_title')->orWhere('seo_title', ''))
                ->count();

            $manualCatDrafts = DB::table('manual_categories')
                ->where('is_active', true)
                ->where('seo_status', 'draft')
                ->whereNotNull('draft_seo_title')->where('draft_seo_title', '!=', '')
                ->count();

            $manualCatWithSeo = DB::table('manual_categories')
                ->whereNotNull('seo_title')->where('seo_title', '!=', '')
                ->count();

            $pagesWithSeo = DB::table('seo_page_settings')
                ->whereNotNull('seo_title')->where('seo_title', '!=', '')
                ->count();

            $aiErrors = 0;
            if (DB::getSchemaBuilder()->hasTable('ai_usage_logs')) {
                $aiErrors = DB::table('ai_usage_logs')
                    ->where('status', 'error')
                    ->whereDate('created_at', '>=', now()->subDays(7))
                    ->count();
            }

        } catch (\Throwable) {
            $totalActive = $withOverride = $complete = $partial = $autoOnly = 0;
            $aiDrafts = $pendingApproval = $published = $withEditorialDesc = 0;
            $kaspiCatTotal = $kaspiCatPublished = $kaspiCatFull = $kaspiCatPartial = 0;
            $kaspiCatNone = $kaspiCatDrafts = $kaspiCatBlocking = 0;
            $manualCatTotal = $manualCatActive = $manualCatPublished = $manualCatPartial = 0;
            $manualCatNone = $manualCatDrafts = $manualCatWithSeo = 0;
            $pagesWithSeo = $aiErrors = 0;
        }

        $pct = fn($n, $t) => $t > 0 ? number_format($n / $t * 100, 2) . '%' : '0.00%';

        return [
            Stat::make('Активных товаров', number_format($totalActive, 0, '.', ' '))
                ->description('В каталоге')
                ->color('gray'),

            Stat::make('Индивидуальное SEO', number_format($withOverride, 0, '.', ' '))
                ->description($pct($withOverride, $totalActive) . ' каталога')
                ->color($withOverride > 0 ? 'success' : 'gray'),

            Stat::make('SEO заполнено полностью', number_format($complete, 0, '.', ' '))
                ->description($pct($complete, $totalActive) . ' — title + desc + h1')
                ->color($complete > 0 ? 'success' : 'gray'),

            Stat::make('Частично оптимизировано', number_format($partial, 0, '.', ' '))
                ->description($pct($partial, $totalActive) . ' — не все поля')
                ->color($partial > 0 ? 'warning' : 'gray'),

            Stat::make('Только авто-SEO', number_format($autoOnly, 0, '.', ' '))
                ->description($pct($autoOnly, $totalActive) . ' — без ручного override')
                ->color($autoOnly > 0 ? 'danger' : 'success'),

            Stat::make('AI черновики', number_format($aiDrafts, 0, '.', ' '))
                ->description('Ожидают проверки')
                ->color($aiDrafts > 0 ? 'info' : 'gray'),

            Stat::make('Ожидают согласования', number_format($pendingApproval, 0, '.', ' '))
                ->description('Статус: pending_approval')
                ->color($pendingApproval > 0 ? 'warning' : 'gray'),

            Stat::make('SEO опубликовано', number_format($published, 0, '.', ' '))
                ->description($pct($published, $totalActive) . ' каталога')
                ->color($published > 0 ? 'success' : 'gray'),

            Stat::make('Редакционных описаний', number_format($withEditorialDesc, 0, '.', ' '))
                ->description($pct($withEditorialDesc, $totalActive) . ' каталога')
                ->color($withEditorialDesc > 0 ? 'info' : 'gray'),

            Stat::make('Kaspi-категорий', number_format($kaspiCatTotal, 0, '.', ' '))
                ->description(
                    'Полн: ' . $kaspiCatFull .
                    ' · Частич: ' . $kaspiCatPartial .
                    ' · Пусто: ' . $kaspiCatNone
                )
                ->color($kaspiCatFull > 0 ? 'success' : 'gray'),

            Stat::make('Категории: публикация', $kaspiCatPublished . ' / ' . $kaspiCatTotal)
                ->description($kaspiCatDrafts . ' черновиков' . ($kaspiCatBlocking ? ' · ⛔ ' . $kaspiCatBlocking . ' блок.' : '') . ' (' . $pct($kaspiCatPublished, $kaspiCatTotal) . ')')
                ->color($kaspiCatPublished > 0 ? 'success' : ($kaspiCatDrafts > 0 ? 'warning' : 'gray')),

            Stat::make('Страниц с SEO', number_format($pagesWithSeo, 0, '.', ' '))
                ->description('Коммерческих страниц из 5')
                ->color($pagesWithSeo === 5 ? 'success' : ($pagesWithSeo > 0 ? 'warning' : 'gray')),

            Stat::make('Ошибок AI (7 дней)', number_format($aiErrors, 0, '.', ' '))
                ->description($aiErrors > 0 ? 'Требуют внимания' : 'Всё в порядке')
                ->color($aiErrors > 0 ? 'danger' : 'success'),

            // --- Manual categories SEO (separate block, do not mix with product/Kaspi stats) ---
            Stat::make('Ручных категорий', number_format($manualCatTotal, 0, '.', ' '))
                ->description('Активных: ' . $manualCatActive)
                ->color('gray'),

            Stat::make('Ручные кат.: опубликовано', number_format($manualCatPublished, 0, '.', ' '))
                ->description(
                    'Частично: ' . $manualCatPartial .
                    ' · Нет SEO: ' . $manualCatNone .
                    ($manualCatActive > 0
                        ? ' (' . number_format($manualCatPublished / $manualCatActive * 100, 1) . '% покрытие)'
                        : '')
                )
                ->color($manualCatPublished > 0 ? 'success' : 'gray'),

            Stat::make('Ручные кат.: черновики AI', number_format($manualCatDrafts, 0, '.', ' '))
                ->description('Ожидают публикации')
                ->color($manualCatDrafts > 0 ? 'warning' : 'gray'),
        ];
    }
}
