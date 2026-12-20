<?php

namespace App\Services\Seo;

use App\Models\SeoAiSetting;
use Illuminate\Support\Facades\DB;

final class CategoryScope
{
    /** Traverse active descendants, including products linked to several levels once. */
    public static function ids(bool $manual, string|int $id): array
    {
        $query = DB::table($manual ? 'manual_categories' : 'kaspi_categories');
        if ($manual) {
            $query->where('is_active', 1)->whereNotIn('id', DB::table('supplier_categories')->where('indexable', false)->select('manual_category_id'));
        }
        $seen = [$id];
        $next = $seen;
        while ($next) {
            $next = array_values(array_diff((clone $query)->whereIn('parent_id', $next)->pluck('id')->all(), $seen));
            $seen = array_merge($seen, $next);
        }

        return $seen;
    }

    public static function products(bool $manual, array $ids)
    {
        $links = $manual ? 'product_manual_categories' : 'product_kaspi_categories';
        $products = DB::table('products as p')->where('p.present', 1)
            ->whereNotIn('p.sku', DB::table('supplier_products')->where('indexable', false)->select('sku'))
            ->whereIn('p.sku', DB::table($links)->whereIn($manual ? 'manual_category_id' : 'category_id', $ids)->select('sku'));
        if (! $manual) {
            $products->whereIn('p.sku', DB::table('kaspi_content as e')->join('kaspi_lookup as kl', function ($j) {
                $j->on('kl.sku', '=', 'e.sku')->on('kl.url', '=', 'e.url');
            })->where('e.status', 'ready')->where('kl.status', 'resolved')->select('e.sku'));
        }

        return $products;
    }

    public static function validDraft(object $row): bool
    {
        if ($row->has_blocking_warnings ?? false) {
            return false;
        }
        foreach (['draft_seo_title', 'draft_meta_description', 'draft_h1', 'draft_seo_text'] as $key) {
            $value = trim($row->$key ?? '');
            if ($value === '' || SeoGenerationService::hasBrokenText($value)) {
                return false;
            }
        }

        return true;
    }

    public static function candidates(bool $manual, SeoGenerationService $service): array
    {
        $query = $manual ? DB::table('manual_categories')->where('is_active', 1)
            ->whereNotIn('id', DB::table('supplier_categories')->where('indexable', false)->select('manual_category_id'))
            : DB::table('kaspi_categories as k')->leftJoin('kaspi_category_overrides as o', 'o.category_id', '=', 'k.id')
                ->whereNotNull('k.url_slug')->select('o.*', 'k.id as id');
        $auto = SeoAiSetting::current()->auto_publish_categories_on_success;
        $pending = [];
        foreach ($query->get() as $row) {
            $id = $row->id;
            if (($row->seo_status ?? null) === 'published' && ! empty($row->draft_seo_title)) {
                continue;
            }
            if (! empty($row->draft_seo_title)) {
                if ($auto && self::validDraft($row) && self::products($manual, self::ids($manual, $id))->exists()) {
                    DB::transaction(function () use ($manual, $id, $service, $row) {
                        $fresh = DB::table($manual ? 'manual_categories' : 'kaspi_category_overrides')->where($manual ? 'id' : 'category_id', $id)->lockForUpdate()->first();
                        if (! $fresh || $fresh->seo_status === 'published' || ! self::validDraft($fresh) || $fresh->draft_seo_title !== $row->draft_seo_title) {
                            return;
                        }
                        if ($manual) {
                            $service->publishManualCategoryDraft($id);
                        } else {
                            $service->publishCategoryDraft($id);
                        }
                    });
                }

                continue;
            }
            if (($row->seo_status ?? '') === 'published' && filled($row->seo_title) && filled($row->h1) && filled($manual ? $row->seo_description : $row->meta_description)) {
                continue;
            }
            if (self::products($manual, self::ids($manual, $id))->exists()) {
                $pending[] = $id;
            }
        }

        return $pending;
    }
}
