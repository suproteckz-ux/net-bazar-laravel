<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ChairsImport extends SupplierImport
{
    private array $conflicts = [];

    public function getConflicts(): array
    {
        return $this->conflicts;
    }

    public function applyRows(array $rows, int $revision, bool $daily): void
    {
        $seen     = [];
        $positive = $lost = 0;
        $existing = DB::table('supplier_products')
            ->where('supplier_code', 'chairs')
            ->lockForUpdate()
            ->get()
            ->keyBy('normalized_article');

        if ($daily) {
            abort_unless(count($rows) === $existing->count(), 409);
        }

        foreach ($rows as $row) {
            $this->fields($row, $daily
                ? 'article price quantity'
                : 'article price quantity name brand description attributes category media');

            $article = $row['article'];
            abort_unless(
                is_string($article) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_\-]{0,38}$/D', $article),
                422
            );
            $normalized = self::normalize($article);
            abort_unless(! isset($seen[$normalized]), 422);
            $seen[$normalized] = true;

            $sku     = 'CH-'.$normalized;
            $old     = $existing->get($normalized);
            $product = DB::table('products')->where('sku', $sku)->lockForUpdate()->first();

            abort_unless($old
                ? ($old->sku === $sku && $old->revision < $revision && $product?->source === 'chairs')
                : (! $daily && ! $product),
                409);

            $q = $row['quantity'];
            abort_unless(
                is_int($q) && $q >= 0 && $q <= 2147483647 &&
                is_int($row['price']) && $row['price'] > 0 && $row['price'] <= 2147483647,
                422
            );

            if ($product && $product->quantity > 0) {
                $positive++;
                if (! $q) {
                    $lost++;
                }
            }

            $data = ['quantity' => $q, 'price_kzt' => (string) $row['price'],
                     'available' => (int) ($q > 0), 'last_imported_at' => now()];
            $map  = ['sku' => $sku, 'revision' => $revision, 'observed_at' => now()->toIso8601String()];

            if (! $daily) {
                foreach (['name', 'brand', 'description'] as $key) {
                    $this->publicText($row[$key], $key === 'description' ? 60000 : 255, $key === 'description');
                }
                abort_unless(is_array($row['attributes']) && is_array($row['media']), 422);
                foreach ($row['attributes'] as $key => $value) {
                    abort_unless(in_array($key, [
                        'Материал обивки', 'Цвет', 'Максимальная нагрузка', 'Гарантия', 'Тип',
                        'Механизм качания', 'Подголовник', 'Подлокотники', 'Основание', 'Ролики',
                        'Высота регулировки', 'Материал основания', 'Спинка', 'Обивка',
                        'Крестовина', 'Вес', 'Размер', 'Штрихкод',
                    ], true), 422);
                    $this->publicText($value, 1000, false);
                }
                foreach ($row['media'] as $file) {
                    abort_unless(is_string($file['encoded'] ?? null) && $file['encoded'] !== '@stored', 403);
                }
                $images = $this->media($row['media'], true);
                $links  = $this->buildCategories($row['category'], $revision);
                $data  += ['name' => $row['name'], 'brand' => $row['brand']];
                $map   += ['article' => $article, 'normalized_article' => $normalized,
                           'attributes' => json_encode($row['attributes'], JSON_UNESCAPED_UNICODE),
                           'indexable'  => $old?->indexable ?? true];
                if (! $old || $images) {
                    $data['source_photos_json'] = json_encode(array_values($images));
                    $map['media'] = json_encode(array_keys($images));
                }
                if (! $old || $row['description'] !== '') {
                    $map['description'] = $data['source_description'] = $row['description'];
                }
            }

            if (! $daily) {
                // Cross-catalog deduplication: report if another supplier already holds this article
                $dup = DB::table('supplier_products as sp')
                    ->join('products as p', 'p.sku', '=', 'sp.sku')
                    ->where('sp.normalized_article', $normalized)
                    ->whereIn('sp.supplier_code', ['io', 'vivid'])
                    ->select('sp.supplier_code', 'sp.sku', 'p.name', 'p.brand')
                    ->first();
                if ($dup) {
                    $this->conflicts[] = [
                        'article'          => $article,
                        'chairs_sku'       => $sku,
                        'other_supplier'   => $dup->supplier_code,
                        'other_sku'        => $dup->sku,
                        'other_name'       => $dup->name,
                    ];
                }
            }

            if (! $old) {
                $slug = Str::limit(Str::slug($row['name']), 140, '').'-'.strtolower($sku);
                abort_if(
                    DB::table('products')->whereIn('url_slug', [$slug, $sku])->orWhere('sku', $slug)->exists() ||
                    DB::table('catalog_sku_aliases')->where('old_sku', $sku)->orWhere('new_sku', $sku)->exists() ||
                    DB::table('stock_pp3')->where('sku', $sku)->exists(),
                    409
                );
                DB::table('source_categories')->insertOrIgnore([
                    'id' => '__export_no_category__', 'name' => '', 'path' => '', 'present' => 0,
                ]);
                DB::table('products')->insert($data + [
                    'sku' => $sku, 'source' => 'chairs', 'url_slug' => $slug,
                    'exclude_from_feed_sync' => 1, 'present' => 1,
                    'source_offer_id' => $sku, 'source_category_id' => '__export_no_category__',
                    'source_category_path' => '',
                ]);
            } else {
                DB::table('products')->where('source', 'chairs')->where('sku', $sku)->update($data);
            }

            DB::table('supplier_products')->updateOrInsert(
                ['supplier_code' => 'chairs', 'external_product_id' => $article],
                $map
            );

            if (! $daily) {
                DB::table('product_manual_categories')->where('sku', $sku)
                    ->whereIn('manual_category_id',
                        DB::table('supplier_categories')->select('manual_category_id')->where('supplier_code', 'chairs'))
                    ->delete();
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

            DB::table('stock_pp3')->updateOrInsert(['sku' => $sku], [
                'export_sku' => $sku, 'match_method' => 'exact',
                'raw_stock'  => $q, 'quantity' => $q, 'source_available' => $data['available'],
                'preorder_days' => 0, 'state' => $q ? 'in_stock' : 'out_of_stock',
                'present_export' => 1, 'updated_at' => now()->toISOString(),
            ]);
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
        abort_if(preg_match('~https?://|www\.|@|<[^>]+>~iu', $value), 422);
    }

    private function buildCategories(string $catName, int $revision): array
    {
        $links = [];

        $rootId = $this->ensureCategory(
            'chairs-root', 'Офисные кресла', 'chairs-ofisnye-kresla', null, $revision
        );
        $links[] = $rootId;

        if ($catName !== '' && $catName !== 'Офисные кресла') {
            $key    = 'chairs-sub-'.hash('sha256', $catName);
            $slug   = 'chairs-'.Str::slug($catName);
            $links[] = $this->ensureCategory($key, $catName, $slug, $rootId, $revision);
        }

        return $links;
    }

    private function ensureCategory(string $key, string $name, string $slug, ?int $parentId, int $revision): int
    {
        $identity = ['supplier_code' => 'chairs', 'external_category_id' => $key];
        $existing = DB::table('supplier_categories')->where($identity)->value('manual_category_id');
        if ($existing) {
            return $existing;
        }

        $candidate = $slug;
        $i = 1;
        while (DB::table('manual_categories')->where('slug', $candidate)->exists()) {
            $candidate = $slug.'-'.$i++;
        }

        $id = DB::table('manual_categories')->insertGetId([
            'name' => $name, 'slug' => $candidate,
            'is_active' => true, 'parent_id' => $parentId, 'kaspi_parent_id' => null,
        ]);
        DB::table('supplier_categories')->insert($identity + [
            'manual_category_id' => $id, 'source_name' => $name,
            'revision' => $revision, 'indexable' => true,
        ]);

        return $id;
    }
}
