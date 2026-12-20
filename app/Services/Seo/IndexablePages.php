<?php

namespace App\Services\Seo;

use App\Http\Controllers\CatalogController;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class IndexablePages
{
    public function paths(): array
    {
        $paths = array_fill_keys(['/', '/catalog', '/about', '/contacts', '/delivery-payment'], 'page');
        foreach (CatalogController::marketingPageSlugs() as $slug) {
            $paths['/catalog/'.$slug] = 'page';
        }
        foreach (DB::table('products')->where('present', 1)->whereNotIn('sku', DB::table('supplier_products')->where('indexable', false)->select('sku'))->whereNotNull('url_slug')->pluck('url_slug') as $slug) {
            $paths['/product/'.$slug] = 'product';
        }
        foreach (DB::table('manual_categories')->where('is_active', 1)->whereNotIn('id', DB::table('supplier_categories')->where('indexable', false)->select('manual_category_id'))->pluck('slug') as $slug) {
            $paths['/category/'.$slug] = 'manual_category';
        }
        foreach (DB::table('kaspi_categories')->whereNotNull('url_slug')->pluck('url_slug') as $slug) {
            $paths['/catalog/'.$slug] = 'category';
        }

        return $paths;
    }

    public function coverage(int $id, string $from, string $to): array
    {
        $paths = $this->paths();
        $start = CarbonImmutable::parse($from);
        $prior = $start->subDays((int) $start->diffInDays($to, true) + 1)->toDateString();
        $groups = ['История GSC' => [], 'Выбранный период' => [], 'Предыдущий период' => [], 'Актуальные в периоде' => []];
        $types = ['product' => 'Товары', 'category' => 'Kaspi-категории', 'manual_category' => 'Ручные категории', 'page' => 'Коммерческие страницы'];
        $issues = [];
        $counts = array_fill_keys([...array_values($types), 'Технические URL', 'Устаревшие URL', 'Неопознанные URL'], 0);
        $rows = DB::table('gsc_page_stats')->where('gsc_setting_id', $id)->groupBy('page')
            ->selectRaw("page, MAX(CASE WHEN entity_id IS NOT NULL AND entity_type IN ('product','manual_category','category','page') THEN 1 ELSE 0 END) AS linked")
            ->selectRaw('MAX(CASE WHEN date BETWEEN ? AND ? THEN 1 ELSE 0 END) AS selected, MAX(CASE WHEN date >= ? AND date < ? THEN 1 ELSE 0 END) AS previous', [$from, $to, $prior, $from])
            ->selectRaw("MAX(CASE WHEN date BETWEEN ? AND ? AND entity_id IS NOT NULL AND entity_type IN ('product','manual_category','category','page') THEN 1 ELSE 0 END) AS cur_map, MAX(CASE WHEN date >= ? AND date < ? AND entity_id IS NOT NULL AND entity_type IN ('product','manual_category','category','page') THEN 1 ELSE 0 END) AS prev_map", [$from, $to, $prior, $from])->cursor();
        foreach ($rows as $r) {
            $url = $r->page;
            $path = parse_url($url, PHP_URL_PATH) ?: '/';
            $technical = str_contains($url, '?') || preg_match('~^/(admin|search|cart|checkout|api|livewire)(/|$)~', $path);
            $type = $technical ? 'Технические URL' : ($types[$paths[$path] ?? ''] ?? (preg_match('~^/(p\d+|g\d+|product/|catalog/|category/)~', $path) ? 'Устаревшие URL' : 'Неопознанные URL'));
            $counts[$type] = ($counts[$type] ?? 0) + 1;
            $groups['История GSC'][] = (int) $r->linked;
            if ($r->previous) {
                $groups['Предыдущий период'][] = (int) $r->prev_map;
            }
            if ($r->selected) {
                $groups['Выбранный период'][] = (int) $r->cur_map;
                if (! $technical && isset($paths[$path]) && $url === rtrim(config('app.url'), '/').$path) {
                    $groups['Актуальные в периоде'][] = (int) $r->cur_map;
                }
            }
            if (! $r->linked || ($r->selected && ! $r->cur_map)) {
                $issues[] = ['page' => e($url), 'type' => $type, 'reason' => $technical ? 'Параметры или служебный маршрут' : (isset($paths[$path]) ? 'В данных GSC отсутствует привязка' : 'Путь отсутствует среди текущих страниц')];
            }
        }
        $summary = [];
        foreach ($groups as $name => $items) {
            $total = count($items);
            $mapped = array_sum($items);
            $summary[$name] = [$total, $mapped, $total - $mapped, $total ? round(100 * $mapped / $total, 2) : null];
        }

        return compact('summary','counts','issues');
    }
}
