<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;

class CatalogFilters
{
    public const KEYS = ['brand', 'min_price', 'max_price', 'stock', 'sort'];

    public static function apply(Builder $query): array
    {
        $brands = (clone $query)->select('p.brand')->distinct()->whereNotNull('p.brand')
            ->whereRaw("LOWER(TRIM(p.brand)) NOT IN ('', 'no brand')")
            ->orderBy('p.brand')->pluck('p.brand');
        $filters = array_filter(request()->query(), fn ($v, $k) =>
            in_array($k, self::KEYS, true) && is_string($v) && $v !== '', ARRAY_FILTER_USE_BOTH);
        if (isset($filters['brand'])) {
            $query->where('p.brand', $filters['brand']);
        }
        foreach (['min_price' => '>=', 'max_price' => '<='] as $field => $op) {
            if (isset($filters[$field]) && preg_match('/^\d{1,12}$/D', $filters[$field])) {
                $query->whereRaw("CAST(p.price_kzt AS DECIMAL(18,2)) {$op} ?", [(int) $filters[$field]]);
            }
        }
        if (($filters['stock'] ?? '') === '1') {
            $query->where('p.available', 1);
        }
        $query->leftJoin('stock_pp3 as stock', 'stock.sku', '=', 'p.sku')
            ->addSelect('stock.state as stock_state');
        match ($filters['sort'] ?? '') {
            'cheap' => $query->orderByRaw('CAST(p.price_kzt AS DECIMAL(18,2)) ASC'),
            'expensive' => $query->orderByRaw('CAST(p.price_kzt AS DECIMAL(18,2)) DESC'),
            'name' => $query->orderBy('p.name'),
            'stock' => $query->orderByDesc('p.available'),
            default => null,
        };

        return compact('brands', 'filters');
    }
}
