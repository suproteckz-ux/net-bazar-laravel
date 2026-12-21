<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SupplierImport
{
    private array $nodes = [];

    private bool $dry = false;

    private int $revision;

    private bool $full;

    protected function fields(mixed $row, string $keys): void
    {
        $required = explode(' ', $keys);
        abort_unless(is_array($row) && count($row) === count($required) && ! array_diff($required, array_keys($row)), 422);
    }

    protected function label(mixed $value, int $max = 255): void
    {
        abort_unless(is_string($value) && trim($value) !== '' && mb_strlen($value) <= $max, 422);
    }

    public static function normalize(string $article): string
    {
        return mb_strtolower(preg_replace('/[^\pL\pN]/u', '', $article));
    }

    public function apply(string $action, array $body): array
    {
        $this->dry = $action === 'validate';
        $this->full = in_array(config('suppliers.io.mode'), ['full', 'bulk'], true);
        $this->fields($body, 'operation_id supplier revision '.match ($action) {
            'categories' => 'categories','validate' => 'categories entries',default => 'entries'
        });
        abort_unless($body['supplier'] === 'io' && is_int($body['revision']) && $body['revision'] > 0, 422);
        $this->revision = $body['revision'];
        $results = [];
        foreach (['categories', 'entries'] as $type) {
            if (! array_key_exists($type, $body)) {
                continue;
            }
            $rows = $body[$type];
            abort_unless(is_array($rows) && array_is_list($rows) && count($rows) > 0 && count($rows) <= ($type === 'categories' ? 500 : 100), 422);
            foreach ($rows as $row) {
                $category = $type === 'categories';
                $id = $row['external_id'] ?? null;
                abort_unless(is_string($id) && preg_match('/^[0-9]{1,64}$/D', $id), 422);
                $key = ($category ? 'io:category:' : 'io:product:').$id;
                abort_unless(($row['key'] ?? null) === $key && ! isset($results[$key]), 422);
                if (config('suppliers.io.mode') === 'pilot') {
                    abort_unless(in_array($id, config('suppliers.io.pilot_'.($category ? 'categories' : 'products')), true), 403);
                }
                [$server,$new] = $category ? $this->category($row) : $this->product($row, $action === 'offers');
                $results[$key] = ['key' => $key, 'id' => $server, 'status' => $new ? 'created' : 'updated', 'revision' => $this->revision];
            }
        }
        if (! $this->dry && $action !== 'offers') {
            $managed = DB::table('supplier_categories')->where('supplier_code', 'io')->pluck('manual_category_id');
            $used = DB::table('product_manual_categories as x')->join('products as p', 'p.sku', '=', 'x.sku')->where('p.present', 1)->where('p.source', 'io')->distinct()->pluck('x.manual_category_id');
            DB::table('manual_categories')->whereIn('id', $managed)->whereIn('id', $used)->update(['is_active' => true]);
            DB::table('manual_categories')->whereIn('id', $managed)->whereNotIn('id', $used)->update(['is_active' => false]);
        }

        return ['operation_id' => $body['operation_id'], 'dry_run' => $this->dry, 'results' => array_values($results)];
    }

    private function category(array $r): array
    {
        $this->fields($r, 'external_id key parent_key source_name name slug kaspi_parent_id');
        $id = $r['external_id'];
        $this->label($r['name']);
        $this->label($r['source_name']);
        abort_unless($r['slug'] === 'io-avtohimiya-'.$id && $r['kaspi_parent_id'] === null, 422);
        $parent = $r['parent_key'];
        abort_unless($id === '1697' ? ($parent === null && $r['name'] === 'АВТОХИМИЯ') : (is_string($parent) && isset($this->nodes[$parent])), 422);
        $identity = ['supplier_code' => 'io', 'external_category_id' => $id];
        $old = DB::table('supplier_categories')->where($identity)->lockForUpdate()->first();
        $local = $old?->manual_category_id;
        abort_if($old && $old->revision >= $this->revision, 409);
        $occupied = DB::table('manual_categories')->where('slug', $r['slug'])->value('id');
        abort_if($occupied !== null && $occupied != $local, 409);
        $data = ['name' => $r['name'], 'parent_id' => $this->nodes[$parent] ?? null];
        if (! $this->dry) {
            if (! $old) {
                $local = DB::table('manual_categories')->insertGetId($data + ['is_active' => false, 'slug' => $r['slug'], 'kaspi_parent_id' => null]);
            } else {
                DB::table('manual_categories')->where('id', $local)->update($data);
            }
            DB::table('supplier_categories')->updateOrInsert($identity, ['manual_category_id' => $local, 'source_name' => $r['source_name'], 'revision' => $this->revision, 'indexable' => config('suppliers.io.mode') === 'full' || ($old->indexable ?? false)]);
        }
        $this->nodes[$r['key']] = $local ?? -1;

        return [$local, ! $old];
    }

    protected function media(mixed $files, bool $allowEmpty = false): array
    {
        abort_unless(is_array($files) && array_is_list($files) && ($allowEmpty || $this->full || count($files) > 0) && count($files) <= 25, 422);
        $images = [];
        foreach ($files as $f) {
            $this->fields($f, 'filename bytes sha256 encoded');
            $h = $f['sha256'];
            abort_unless(is_string($h) && preg_match('/^[a-f0-9]{64}$/D', $h) && ! isset($images[$h]) && is_int($f['bytes']) && $f['bytes'] > 0 && $f['bytes'] <= 10485760 && (is_string($f['encoded']) || is_array($f['encoded'])) && is_string($f['filename']), 422);
            if (is_array($f['encoded'])) {
                $data = SupplierParts::read($f['encoded'], $f['bytes']);
            } elseif ($f['encoded'] === '@stored') {
                abort_unless(config('suppliers.io.mode') === 'bulk', 403);
                $encoded = DB::table('supplier_media')->where('sha256', $h)->value('encoded');
                abort_unless($encoded, 409);
                $data = base64_decode($encoded, true);
            } else {
                $data = base64_decode($f['encoded'], true);
            }
            abort_unless($data !== false && strlen($data) === $f['bytes'] && hash('sha256', $data) === $h, 422);
            $mime = (@getimagesizefromstring($data))['mime'] ?? '';
            $ext = ['image/jpeg' => 'jpe?g', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$mime] ?? null;
            abort_unless($ext && preg_match('/^'.substr($h, 0, 24).'\.'.$ext.'$/D', $f['filename']), 422);
            abort_if(DB::table('supplier_media')->where('sha256', 'like', substr($h, 0, 24).'%')->where('sha256', '!=', $h)->exists(), 409);
            if (! $this->dry) {
                DB::table('supplier_media')->insertOrIgnore(['sha256' => $h, 'encoded' => base64_encode($data), 'mime' => $mime]);
            }
            $images[$h] = '/supplier-images/'.$h;
        }

        return $images;
    }

    private function product(array $r, bool $patch): array
    {
        $this->fields($r, 'key external_id sku observed_at offer'.($patch ? '' : ' content media'));
        $sku = $r['sku'];
        $identity = ['supplier_code' => 'io', 'external_product_id' => $r['external_id']];
        abort_unless($sku === 'IO-'.$r['external_id'] && is_string($r['observed_at']) && ($date = date_create_immutable_from_format('Y-m-d H:i:sP', $r['observed_at'])) && $date->format('Y-m-d H:i:sP') === $r['observed_at'], 422);
        $old = DB::table('supplier_products')->where($identity)->lockForUpdate()->first();
        $p = DB::table('products')->where('sku', $sku)->lockForUpdate()->first();
        abort_unless($old ? ($old->sku === $sku && $p?->source === 'io' && $old->revision < $this->revision && strtotime($old->observed_at) <= strtotime($r['observed_at'])) : (! $patch && ! $p), 409);
        abort_if(DB::table('catalog_sku_aliases')->where('old_sku', $sku)->orWhere('new_sku', $sku)->exists(), 409);
        $o = $r['offer'];
        $this->fields($o, 'quantity available price_kzt stock_state delivery_days');
        $q = $o['quantity'];
        abort_unless(is_int($q) && $q >= 0 && $q <= 2147483647 && is_int($o['price_kzt']) && $o['price_kzt'] > 0 && $o['available'] === (int) ($q > 0) && $o['stock_state'] === ($q ? 'in_stock' : 'out_of_stock') && $o['delivery_days'] === ($q ? [1, 2] : null), 422);
        $data = ['quantity' => $q, 'available' => $o['available'], 'price_kzt' => (string) $o['price_kzt'], 'last_imported_at' => now()];
        $map = ['sku' => $sku, 'observed_at' => $r['observed_at'], 'revision' => $this->revision, 'delivery_min_days' => $q ? 1 : null, 'delivery_max_days' => $q ? 2 : null];
        if (! $patch) {
            $c = $r['content'];
            $this->fields($c, 'name brand article description attributes category_keys');
            foreach (['name', 'brand', 'article'] as $field) {
                $this->label($c[$field]);
            }
            if (! $this->full || $c['description'] !== null) {
                $this->label($c['description'], 60000);
            }
            $c['description'] ??= '';
            abort_unless(is_array($c['attributes']), 422);
            foreach ($c['attributes'] as $k => $v) {
                abort_unless(in_array($k, ['Применение', 'Номера аналогов', 'Оригинальный номер товара (OEM)', 'Характеристики', 'Штрихкод', 'Статус товара'], true), 422);
                $this->label($v, 60000);
            }
            $keys = $c['category_keys'];
            abort_unless(is_array($keys) && array_is_list($keys) && count($keys) >= 2 && $keys[0] === 'io:category:1697', 422);
            $links = [];
            foreach ($keys as $key) {
                abort_unless(is_string($key) && preg_match('/^io:category:([0-9]+)$/D', $key, $match) && ! isset($links[$key]), 422);
                if (config('suppliers.io.mode') === 'pilot') {
                    abort_unless(in_array($match[1], config('suppliers.io.pilot_categories'), true), 403);
                }
                $links[$key] = $this->dry ? ($this->nodes[$key] ?? null) : DB::table('supplier_categories')->where('supplier_code', 'io')->where('external_category_id', $match[1])->value('manual_category_id');
                abort_unless($links[$key], 409);
            }
            $images = $this->media($r['media']);
            $data += ['name' => $c['name'], 'brand' => $c['brand'], 'source_description' => $c['description'], 'source_photos_json' => json_encode(array_values($images))];
            $map += ['article' => $c['article'], 'normalized_article' => self::normalize($c['article']), 'description' => $c['description'], 'attributes' => json_encode($c['attributes'], JSON_UNESCAPED_UNICODE), 'media' => json_encode(array_keys($images)), 'indexable' => config('suppliers.io.mode') === 'full' || ($old->indexable ?? false)];
            if ($old && ((! $images && json_decode($old->media, true)) || ($c['description'] === '' && $old->description !== ''))) {
                abort(409);
            }
            if (! $old) {
                $slug = Str::limit(Str::slug($c['name']), 140, '').'-'.strtolower($sku);
                abort_if(DB::table('products')->where('url_slug', $slug)->orWhere('url_slug', $sku)->orWhere('sku', $slug)->exists(), 409);
                $data += ['url_slug' => $slug, 'sku' => $sku, 'source' => 'io', 'exclude_from_feed_sync' => 1, 'present' => 1, 'source_offer_id' => $sku, 'source_category_id' => '__export_no_category__', 'source_category_path' => ''];
            }
        }
        if (! $this->dry) {
            if (! $old) {
                DB::table('source_categories')->insertOrIgnore(['id' => '__export_no_category__', 'name' => '', 'path' => '', 'present' => 0]);
                DB::table('products')->insert($data);
            } else {
                DB::table('products')->where('sku', $sku)->where('source', 'io')->update($data);
            }
            DB::table('supplier_products')->updateOrInsert($identity, $map);
            if (! $patch) {
                DB::table('product_manual_categories')->where('sku', $sku)->whereIn('manual_category_id', DB::table('supplier_categories')->where('supplier_code', 'io')->select('manual_category_id'))->delete();
                foreach ($links as $link) {
                    DB::table('product_manual_categories')->insert(['sku' => $sku, 'manual_category_id' => $link]);
                }
                DB::table('supplier_product_media')->where('sku', $sku)->delete();
                foreach ($images as $hash => $url) {
                    DB::table('supplier_product_media')->insert(['sku' => $sku, 'sha256' => $hash]);
                }
            }
            DB::table('stock_pp3')->updateOrInsert(['sku' => $sku], ['export_sku' => $sku, 'match_method' => 'exact', 'raw_stock' => $q, 'quantity' => $q, 'source_available' => $o['available'], 'preorder_days' => 0, 'state' => $o['stock_state'], 'present_export' => 1, 'updated_at' => now()->toISOString()]);
        }

        return [$sku, ! $old];
    }
}
