<?php

namespace App\Http\Controllers\Api;

use App\Services\SupplierImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DailyOffersController
{
    public function __invoke(Request $request)
    {
        $hash = config('suppliers.io.offers_hash');
        abort_unless(is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash), 404);
        $token = $request->bearerToken();
        abort_unless($token && hash_equals($hash, hash('sha256', $token)), 403);
        abort_unless(config('suppliers.io.mode') === 'off', 409);
        $links = DB::table('supplier_products')->where('supplier_code', 'io')->orderBy('sku');
        if ($request->isMethod('GET')) {
            return response()->json(['ids' => $links->pluck('external_product_id')])->header('Cache-Control', 'private, no-store');
        }
        abort_unless($request->isJson(), 415);
        $body = $request->json()->all();
        $id = $body['operation_id'] ?? null;
        $rows = $body['entries'] ?? null;
        $at = $body['observed_at'] ?? null;
        abort_unless(count($body) === 3 && is_string($id) && Str::isUuid($id) && is_array($rows) && array_is_list($rows) && $rows && is_string($at) && strlen($at) === 25, 422);
        $date = date_create_immutable_from_format('Y-m-d H:i:sP', $at);
        abort_unless($date && $date->format('Y-m-d H:i:sP') === $at, 422);

        return DB::transaction(function () use ($links, $body, $id, $rows, $at, $date) {
            $key = ['supplier_code' => 'io', 'operation_id' => $id];
            $digest = hash('sha256', 'daily'.json_encode($body, JSON_THROW_ON_ERROR));
            $ops = DB::table('supplier_operations');
            if (! $ops->insertOrIgnore($key + ['action' => 'daily', 'digest' => $digest])) {
                $saved = $ops->where($key)->lockForUpdate()->first();
                abort_unless($saved && hash_equals($saved->digest, $digest) && $saved->result, 409);

                return json_decode($saved->result, true);
            }
            $mapped = (clone $links)->lockForUpdate()->get()->keyBy('sku');
            abort_unless(count($rows) === $mapped->count(), 409);
            $products = DB::table('products')->where('source', 'io')->whereIn('sku', $mapped->keys())->orderBy('sku')->lockForUpdate()->get()->keyBy('sku');
            $revision = $date->getTimestamp() * 1000000;
            abort_if(abs(time() - $date->getTimestamp()) > 1800 || $revision <= $mapped->max('revision'), 409);
            $positive = $lost = $prices = $stocks = $jumps = 0;
            $entries = [];
            foreach ($rows as $row) {
                $external = $row['external_id'] ?? null;
                $q = $row['quantity'] ?? null;
                $p = $row['price_kzt'] ?? null;
                abort_unless(is_string($external) && count($row) === 3 && is_int($q) && $q >= 0 && $q <= 2147483647 && is_int($p) && $p > 0 && $p <= 2147483647, 422);
                $sku = 'IO-'.$external;
                $old = $products->pull($sku);
                abort_unless($old && $mapped->get($sku)?->external_product_id === $external, 409);
                $positive += (int) ($old->quantity > 0);
                $lost += (int) ($old->quantity > 0 && ! $q);
                $prices += (int) ($p !== (int) $old->price_kzt);
                $stocks += (int) ($q !== (int) $old->quantity);
                $jumps += (int) (abs($p - $old->price_kzt) * 10 >= 3 * $old->price_kzt);
                if ($q === (int) $old->quantity && $p === (int) $old->price_kzt) {
                    continue;
                }
                $entries[] = ['external_id' => $external, 'key' => 'io:product:'.$external, 'sku' => $sku, 'observed_at' => $at, 'offer' => ['price_kzt' => $p, 'quantity' => $q, 'available' => (int) ($q > 0), 'stock_state' => $q ? 'in_stock' : 'out_of_stock', 'delivery_days' => $q ? [1, 2] : null]];
            }
            abort_if(! array_sum(array_column($rows, 'quantity')) || ($positive && $lost * 10 >= $positive * 3) || $jumps * 10 >= count($rows) * 3, 422);
            foreach (array_chunk($entries, 100) as $chunk) {
                (new SupplierImport)->apply('offers', ['operation_id' => $id, 'supplier' => 'io', 'revision' => $revision, 'entries' => $chunk]);
            }
            $result = ['operation_id' => $id, 'received' => count($rows), 'prices' => $prices, 'stocks' => $stocks, 'skipped' => count($rows) - count($entries)];
            $ops->where($key)->update(['result' => json_encode($result,JSON_THROW_ON_ERROR)]);

            return $result;
        }, 3);
    }
}
