<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SitemapController;
use App\Services\SupplierAudit;
use App\Services\SupplierImport;
use App\Services\SupplierParts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SupplierController extends Controller
{
    public function state(Request $request): JsonResponse
    {
        if ($request->query('audit') === '1') {
            abort_unless(config('suppliers.io.mode') === 'bulk', 403);

            return response()->json(SupplierAudit::report())->header('Cache-Control', 'no-store');
        }
        $operation = $request->query('operation_id');
        if ($operation !== null) {
            abort_unless(is_string($operation) && Str::isUuid($operation), 422);
            $json = DB::table('supplier_operations')->where('supplier_code', 'io')->where('operation_id', $operation)->value('result');
            abort_unless($json, 404);

            return response()->json(json_decode($json, true));
        }

        return response()->json([
            'products' => DB::table('supplier_products')->where('supplier_code', 'io')->get(['external_product_id', 'sku', 'revision']),
            'categories' => DB::table('supplier_categories')->where('supplier_code', 'io')->get(['external_category_id', 'manual_category_id', 'revision']),
        ]);
    }

    public function part(Request $request, string $hash): JsonResponse
    {
        SupplierParts::put($hash, $request->getContent());

        return response()->json(['sha256' => $hash]);
    }

    public function image(string $hash)
    {
        $row = DB::table('supplier_media as m')->join('supplier_product_media as x', 'x.sha256', '=', 'm.sha256')
            ->join('products as p', 'p.sku', '=', 'x.sku')->whereIn('p.source', ['io', 'vivid'])->where('p.present', 1)
            ->where('m.sha256', $hash)->select('m.encoded', 'm.mime')->first();
        abort_unless($row, 404);

        // Serve watermark-removed version when available; fall back to original blob.
        $cleanPath = storage_path('app/private/io-clean/'.$hash.'.png');
        if (is_file($cleanPath)) {
            return response(file_get_contents($cleanPath), 200, ['Content-Type' => 'image/png',
                'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'public, max-age=86400']);
        }

        return response(base64_decode($row->encoded, true), 200, ['Content-Type' => $row->mime,
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'public, max-age=86400']);
    }

    public function validatePlan(Request $request): JsonResponse
    {
        return $this->process($request, 'validate');
    }

    public function categories(Request $request): JsonResponse
    {
        return $this->process($request, 'categories');
    }

    public function products(Request $request): JsonResponse
    {
        return $this->process($request, 'products');
    }

    public function offers(Request $request): JsonResponse
    {
        return $this->process($request, 'offers');
    }

    private function process(Request $request, string $action): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        $payload = $request->json()->all();
        $dry = $action === 'validate';
        $id = $payload['operation_id'] ?? null;
        abort_unless(is_string($id) && Str::isUuid($id), 422);
        $digest = hash('sha256', $action.json_encode($payload, JSON_THROW_ON_ERROR));
        $identity = ['supplier_code' => 'io', 'operation_id' => $id];
        $result = DB::transaction(function () use ($payload, $identity, $digest, $dry, $action) {
            if (! $dry) {
                $created = DB::table('supplier_operations')->insertOrIgnore($identity + ['action' => $action, 'digest' => $digest]);
                if (! $created) {
                    $saved = DB::table('supplier_operations')->where($identity)->lockForUpdate()->first();
                    abort_unless($saved && hash_equals($saved->digest, $digest) && $saved->result, 409);

                    return json_decode($saved->result, true);
                }
            }
            $result = (new SupplierImport)->apply($action, $payload);
            if (! $dry) {
                DB::table('supplier_operations')->where($identity)->update(['result' => json_encode($result, JSON_THROW_ON_ERROR)]);
            }

            return $result;
        }, 3);
        if (! $dry && $action !== 'offers' && config('suppliers.io.mode') !== 'bulk') {
            SitemapController::forgetProductCache();
            $host = parse_url(rtrim(config('netbazar.contact.site_url'), '/'), PHP_URL_HOST) ?: 'default';
            Cache::forget("sitemap.$host:manual-categories");
        }

        return response()->json($result);
    }
}
