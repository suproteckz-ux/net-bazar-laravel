<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class IoCleanPhotosController
{
    private const MAX_BATCH = 50;

    private const MAX_PNG_BYTES = 5 * 1024 * 1024;

    public function store(Request $request): JsonResponse
    {
        $photos = $request->json('photos');
        if (! is_array($photos) || empty($photos) || count($photos) > self::MAX_BATCH) {
            return response()->json(['error' => 'invalid_batch'], 422);
        }

        $cleanDir = storage_path('app/private/io-clean');
        @mkdir($cleanDir, 0755, true);

        $processed = 0;
        $skipped = 0;
        $errors = 0;
        $details = [];

        foreach ($photos as $item) {
            $sha256 = $item['sha256'] ?? null;
            $encoded = $item['encoded'] ?? null;
            $score = isset($item['score']) ? (float) $item['score'] : 0.0;
            $residual = isset($item['residual']) ? (float) $item['residual'] : 0.0;

            if (! is_string($sha256) || ! preg_match('/^[a-f0-9]{64}$/D', $sha256)
                || ! is_string($encoded)) {
                $errors++;
                $details[] = ['sha256' => (string) ($sha256 ?? ''), 'status' => 'invalid'];
                continue;
            }

            // Skip already published
            $cleanPath = $cleanDir.'/'.$sha256.'.png';
            if (is_file($cleanPath) || DB::table('supplier_media_io_clean')->where('original_sha256', $sha256)->exists()) {
                $skipped++;
                $details[] = ['sha256' => $sha256, 'status' => 'skipped'];
                continue;
            }

            // Decode and validate PNG
            $decoded = base64_decode($encoded, true);
            if ($decoded === false || strlen($decoded) < 8 || ! str_starts_with($decoded, "\x89PNG")) {
                $errors++;
                $details[] = ['sha256' => $sha256, 'status' => 'invalid_png'];
                continue;
            }
            if (strlen($decoded) > self::MAX_PNG_BYTES) {
                $errors++;
                $details[] = ['sha256' => $sha256, 'status' => 'too_large'];
                continue;
            }

            // Verify sha256 is a known IO product photo
            $exists = DB::table('supplier_product_media as x')
                ->join('products as p', 'p.sku', '=', 'x.sku')
                ->where('p.source', 'io')
                ->where('x.sha256', $sha256)
                ->exists();

            if (! $exists) {
                $errors++;
                $details[] = ['sha256' => $sha256, 'status' => 'unknown_photo'];
                Log::warning('io.clean_photos.unknown', ['sha256' => $sha256]);
                continue;
            }

            // Write clean PNG atomically
            $tmp = $cleanPath.'.'.getmypid().'.tmp';
            if (file_put_contents($tmp, $decoded, LOCK_EX) === false) {
                $errors++;
                $details[] = ['sha256' => $sha256, 'status' => 'write_failed'];
                continue;
            }
            rename($tmp, $cleanPath);

            $outputSha256 = hash('sha256', $decoded);
            DB::table('supplier_media_io_clean')->insertOrIgnore([
                'original_sha256' => $sha256,
                'output_sha256' => $outputSha256,
                'score' => $score,
                'residual' => $residual,
            ]);

            $processed++;
            $details[] = ['sha256' => $sha256, 'status' => 'published'];
        }

        return response()->json(compact('processed', 'skipped', 'errors', 'details'));
    }

    public function check(Request $request): JsonResponse
    {
        $sha256s = $request->json('sha256s');
        if (! is_array($sha256s) || count($sha256s) > 1000) {
            return response()->json(['error' => 'invalid_input'], 422);
        }
        $valid = array_values(array_filter($sha256s, fn ($s) => is_string($s) && preg_match('/^[a-f0-9]{64}$/D', $s)));
        $published = DB::table('supplier_media_io_clean')
            ->whereIn('original_sha256', $valid)
            ->pluck('original_sha256')
            ->all();
        $publishedSet = array_flip($published);
        $notPublished = array_values(array_filter($valid, fn ($s) => ! isset($publishedSet[$s])));

        return response()->json([
            'published_count'     => count($published),
            'not_published_count' => count($notPublished),
            'not_published'       => $notPublished,
        ]);
    }

    public function status(): JsonResponse
    {
        $total = DB::table('supplier_media_io_clean')->count();
        $latest = DB::table('supplier_media_io_clean')->orderByDesc('published_at')->value('published_at');

        return response()->json([
            'published' => $total,
            'latest_at' => $latest,
        ]);
    }
}
