<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Illuminate\Support\Facades\DB;

class CatalogSyncController extends Controller
{
    private const SAFE_IMAGE_RE    = '/^[a-f0-9]{24}\.(jpg|jpeg|png|webp|gif)$/';
    private const MAX_IMAGE_BYTES  = 10 * 1024 * 1024;

    // ─── POST /api/catalog/products ─────────────────────────────────────────

    public function upsertProducts(Request $request): JsonResponse
    {
        $body = $request->json()->all();
        $rows = $body['products'] ?? null;

        if (!is_array($rows) || count($rows) > 500) {
            return response()->json(['error' => 'Unprocessable Entity'], 422);
        }

        $deletions = $body['deletions'] ?? [];
        if (!is_array($deletions)) {
            return response()->json(['error' => 'Unprocessable Entity'], 422);
        }

        if (count($rows) === 0 && count($deletions) === 0) {
            return response()->json(['error' => 'Unprocessable Entity'], 422);
        }

        $required = ['sku', 'name', 'brand', 'price_kzt', 'quantity', 'available'];
        foreach ($rows as $p) {
            if (!is_array($p)) {
                return response()->json(['error' => 'Unprocessable Entity'], 422);
            }
            foreach ($required as $field) {
                if (!array_key_exists($field, $p)) {
                    return response()->json(['error' => 'Unprocessable Entity'], 422);
                }
            }
            if (!is_string($p['sku']) || !$p['sku'] || $p['sku'] !== trim($p['sku'])) {
                return response()->json(['error' => 'Unprocessable Entity'], 422);
            }
        }

        $upserted = $deleted = 0;

        DB::transaction(function () use ($rows, $deletions, &$upserted, &$deleted) {
            foreach (array_chunk(array_merge(array_column($rows,'sku'),array_filter($deletions,'is_string')),500) as $ids) {
                abort_if(DB::table('products')->whereIn('sku',$ids)->whereIn('source',['io','vivid'])->lockForUpdate()->first(),409);
            }
            // Ensure the sentinel category exists even before all migrations run
            DB::table('source_categories')->insertOrIgnore([
                'id' => '__export_no_category__', 'name' => '', 'path' => '', 'present' => 0,
            ]);

            foreach ($rows as $p) {
                $sku   = $p['sku'];
                $isNew = !DB::table('products')->where('sku', $sku)->exists();

                $productUpdate = [
                    'name'             => (string) $p['name'],
                    'brand'            => (string) $p['brand'],
                    'price_kzt'        => (string) $p['price_kzt'],
                    'quantity'         => (int) $p['quantity'],
                    'available'        => $p['available'] ? 1 : 0,
                    'present'          => 1,
                    'last_imported_at' => now(),
                    // 'source' intentionally omitted: new rows get the 'feed' column
                    // default so they are managed by the hourly catalog-import job;
                    // existing rows keep whatever source they already have (preserves
                    // source='manual' protection for hand-crafted products).
                ];

                if ($isNew) {
                    DB::table('products')->insert(array_merge($productUpdate, [
                        'sku'                  => $sku,
                        'source_offer_id'      => $sku,
                        'source_category_id'   => '__export_no_category__',
                        'source_category_path' => '',
                        'source_description'   => '',
                        'source_photos_json'   => '[]',
                    ]));
                } else {
                    DB::table('products')->where('sku', $sku)->update($productUpdate);
                }

                $state = $p['stock_state'] ?? ($p['available'] ? 'in_stock' : 'out_of_stock');

                DB::table('stock_pp3')->updateOrInsert(
                    ['sku' => $sku],
                    [
                        'export_sku'       => $sku,
                        'match_method'     => 'exact',
                        'raw_stock'        => (int) ($p['raw_stock'] ?? $p['quantity']),
                        'preorder_days'    => (int) ($p['preorder_days'] ?? 0),
                        'source_available' => (int) ($p['source_available'] ?? ($p['available'] ? 1 : 0)),
                        'quantity'         => (int) $p['quantity'],
                        'state'            => $state,
                        'present_export'   => 1,
                        'updated_at'       => now()->toISOString(),
                    ]
                );

                if ($isNew) {
                    DB::table('kaspi_work_queue')->insertOrIgnore([
                        'sku'            => $sku,
                        'widget_pending' => 1,
                        'parser_pending' => 1,
                        'reason'         => 'catalog-api-push',
                        'queued_at'      => now()->toISOString(),
                    ]);
                }

                $upserted++;
            }

            foreach ($deletions as $sku) {
                if (is_string($sku) && trim($sku)) {
                    DB::table('products')->where('sku', $sku)->update(['present' => 0]);
                    $deleted++;
                }
            }
        });

        return response()->json(['upserted' => $upserted, 'deleted' => $deleted]);
    }

    // ─── POST /api/media/images?filename=sha24.ext ───────────────────────────

    public function uploadImage(Request $request): JsonResponse
    {
        $filename = $request->query('filename', '');
        if (!preg_match(self::SAFE_IMAGE_RE, (string) $filename)) {
            return response()->json(['error' => 'Unprocessable Entity'], 422);
        }

        $data = $request->getContent();
        if (!$data || strlen($data) > self::MAX_IMAGE_BYTES) {
            abort(413);
        }

        // Validate image magic bytes: JPEG / PNG / WebP / GIF
        $validMagic = substr($data, 0, 3) === "\xff\xd8\xff"      // JPEG
            || substr($data, 0, 8) === "\x89PNG\r\n\x1a\n"        // PNG
            || substr($data, 0, 4) === 'RIFF'                     // WebP (RIFF container)
            || substr($data, 0, 4) === 'GIF8';                    // GIF
        if (!$validMagic) {
            return response()->json(['error' => 'Unprocessable Entity'], 422);
        }

        $dir = storage_path('app/public/media/images');
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            abort(500);
        }

        $dest = $dir . DIRECTORY_SEPARATOR . $filename;
        $tmp  = $dest . '.tmp';
        file_put_contents($tmp, $data);
        rename($tmp, $dest);

        return response()->json(['stored' => $filename]);
    }

    // ─── GET /media/images/{filename} ────────────────────────────────────────

    public function serveImage(string $filename): BinaryFileResponse
    {
        if (!preg_match(self::SAFE_IMAGE_RE, $filename)) {
            abort(404);
        }
        $path = storage_path('app/public/media/images/' . $filename);
        if (!is_file($path)) {
            abort(404);
        }
        $mime = mime_content_type($path) ?: 'application/octet-stream';
        return response()->file($path, [
            'Content-Type'  => $mime,
            'Cache-Control' => 'public, max-age=31536000',
        ]);
    }
}
