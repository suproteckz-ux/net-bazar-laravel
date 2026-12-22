<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class VividImport extends SupplierImport
{
    public function applyRows(array $rows, int $revision, bool $daily): void
    {
        $seen = [];
        $positive = $lost = 0;
        $existing = DB::table('supplier_products')->where('supplier_code', 'vivid')->orderBy('sku')->lockForUpdate()->get()->keyBy('external_product_id');
        if ($daily) {
            abort_unless(count($rows) === $existing->count(), 409);
        }
        foreach ($rows as $row) {
            $this->fields($row, $daily ? 'id price quantity' : 'id price quantity name brand article category kind description attributes media');
            $id = $row['id'];
            abort_unless(is_string($id) && preg_match('/^[0-9]{1,40}$/D', $id) && ! isset($seen[$id]), 422);
            $seen[$id] = true;
            $sku = 'NB-'.substr(hash('sha256', 'vivid:'.$id), 0, 20);
            $old = $existing->get($id);
            $product = DB::table('products')->where('sku', $sku)->lockForUpdate()->first();
            abort_unless($old ? ($old->sku === $sku && $old->revision < $revision && $product?->source === 'vivid') : (! $daily && ! $product), 409);
            $q = $row['quantity'];
            abort_unless(is_int($q) && $q >= 0 && $q <= 2147483647 && is_int($row['price']) && $row['price'] > 0 && $row['price'] <= 2147483647, 422);
            if ($product && $product->quantity > 0) {
                $positive++;
                if (! $q) {
                    $lost++;
                }
            }
            $data = ['quantity' => $q, 'price_kzt' => (string) $row['price'], 'available' => (int) ($q > 0), 'last_imported_at' => now()];
            $map = ['sku' => $sku, 'revision' => $revision, 'observed_at' => now()->toIso8601String()];
            if (! $daily) {
                foreach (['name', 'article', 'brand', 'category', 'kind', 'description'] as $key) {
                    $this->publicText($row[$key], $key === 'description' ? 60000 : 255, in_array($key, ['description', 'kind']));
                }
                abort_unless(is_array($row['attributes']) && is_array($row['media']), 422);
                foreach ($row['attributes'] as $key => $value) {
                    abort_unless(in_array($key, ['Размер', 'Цоколь', 'Штрихкод', 'Тип', 'Цвет', 'Материал', 'Длина', 'Мощность', 'Напряжение'], true), 422);
                    $this->publicText($value, 1000, false);
                }
                foreach ($row['media'] as $file) {
                    abort_unless(config('suppliers.vivid.images') && is_string($file['encoded'] ?? null) && $file['encoded'] !== '@stored', 403);
                }
                $images = $this->media($row['media'], true);
                $links = $this->categories($row, $revision);
                $data += ['name' => $row['name'], 'brand' => $row['brand']];
                $map += ['article' => $row['article'], 'normalized_article' => self::normalize($row['article']),
                    'attributes' => json_encode($row['attributes'], JSON_UNESCAPED_UNICODE), 'indexable' => $old?->indexable ?? true];
                if (! $old || $images) {
                    $data['source_photos_json'] = json_encode(array_values($images));
                    $map['media'] = json_encode(array_keys($images));
                }
                if (! $old || $row['description'] !== '') {
                    $map['description'] = $data['source_description'] = $row['description'];
                }
            }
            if (! $old) {
                $slug = Str::limit(Str::slug($row['name']), 140, '').'-'.strtolower($sku);
                abort_if(DB::table('products')->whereIn('url_slug', [$slug, $sku])->orWhere('sku', $slug)->exists() ||
                    DB::table('catalog_sku_aliases')->where('old_sku', $sku)->orWhere('new_sku', $sku)->exists() ||
                    DB::table('stock_pp3')->where('sku', $sku)->exists(), 409);
                DB::table('source_categories')->insertOrIgnore(['id' => '__export_no_category__', 'name' => '', 'path' => '', 'present' => 0]);
                DB::table('products')->insert($data + ['sku' => $sku, 'source' => 'vivid', 'url_slug' => $slug, 'exclude_from_feed_sync' => 1, 'present' => 1,
                    'source_offer_id' => $sku, 'source_category_id' => '__export_no_category__', 'source_category_path' => '']);
            } else {
                DB::table('products')->where('source', 'vivid')->where('sku', $sku)->update($data);
            }
            DB::table('supplier_products')->updateOrInsert(['supplier_code' => 'vivid', 'external_product_id' => $id], $map);
            if (! $daily) {
                DB::table('product_manual_categories')->where('sku', $sku)->whereIn('manual_category_id',
                    DB::table('supplier_categories')->select('manual_category_id')->where('supplier_code', 'vivid'))->delete();
                foreach ($links as $link) {
                    DB::table('product_manual_categories')->insert(['sku' => $sku, 'manual_category_id' => $link]);
                }
                if ($images) {
                    DB::table('supplier_product_media')->where('sku', $sku)->delete();
                    foreach (array_keys($images) as $hash) {
                        DB::table('supplier_product_media')->insert(['sku' => $sku, 'sha256' => $hash]);
                    }
                }
            }
            DB::table('stock_pp3')->updateOrInsert(['sku' => $sku], ['export_sku' => $sku, 'match_method' => 'exact',
                'raw_stock' => $q, 'quantity' => $q, 'source_available' => $data['available'], 'preorder_days' => 0,
                'state' => $q ? 'in_stock' : 'out_of_stock', 'present_export' => 1, 'updated_at' => now()->toISOString()]);
        }
        abort_if($lost * 10 > $positive * 3, 409);
        if (! $daily) {
            DB::afterCommit(fn () => \App\Http\Controllers\SitemapController::forgetProductCache());
        }
    }

    private function publicText(mixed $value, int $limit, bool $optional): void
    {
        if ($optional && $value === '') {
            return;
        }
        $this->label($value, $limit);
        abort_if(preg_match('~vivid|вивид|https?://|www\.|@|<[^>]+>|закуп|наценк|b2b~iu', $value), 422);
    }

    private function categories(array $row, int $revision): array
    {
        $links = [];
        $parent = null;
        $path = '';
        foreach (['Автохимия и автоаксессуары', $row['category'], $row['kind']] as $label) {
            if ($label === '') {
                continue;
            }
            $path .= '/'.strlen($label).':'.$label;
            $key = hash('sha256', $path);
            $identity = ['supplier_code' => 'vivid', 'external_category_id' => $key];
            $local = DB::table('supplier_categories')->where($identity)->value('manual_category_id');
            if (! $local) {
                $slug = 'auto-'.substr($key, 0, 18);
                abort_if(DB::table('manual_categories')->where('slug', $slug)->exists(), 409);
                $local = DB::table('manual_categories')->insertGetId(['name' => $label, 'slug' => $slug, 'is_active' => true, 'parent_id' => $parent, 'kaspi_parent_id' => null]);
                DB::table('supplier_categories')->insert($identity + ['manual_category_id' => $local, 'source_name' => $label, 'revision' => $revision, 'indexable' => true]);
            }
            $links[] = $parent = $local;
        }

        return $links;
    }
}
