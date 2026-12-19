<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class KaspiEnrichmentController extends Controller
{
    private const PARTNER_ID = 'Avtoximiya';
    private const CITY_ID = '750000000';
    private const FRAME_BASE = 'https://kaspi.kz/shop/kaspibutton/frame/';

    // ─── Endpoints ──────────────────────────────────────────────────────────

    public function candidates(): JsonResponse
    {
        $candidates = DB::table('kaspi_lookup as k')
            ->join('products as p', 'p.sku', '=', 'k.sku')->where('p.source','!=','io')
            ->leftJoin('kaspi_content as e', function ($join) {
                $join->on('e.sku', '=', 'k.sku')->on('e.url', '=', 'k.url');
            })
            ->where('p.present', 1)
            ->where('k.status', 'resolved')
            ->orderBy('k.sku')
            ->select(['k.sku', 'k.url', 'e.status as content_status'])
            ->get();

        $notFound = DB::table('kaspi_lookup')
            ->where('status', 'not_found')
            ->count();

        return response()->json([
            'candidates' => $candidates,
            'not_found'  => $notFound,
        ]);
    }

    public function storeContent(Request $request): JsonResponse
    {
        $payload = $request->json()->all();

        try {
            $result = $this->storePayload($payload);
        } catch (\InvalidArgumentException) {
            return response()->json(['error' => 'Invalid request payload'], 422);
        }

        // Mirror Python: parser_pending cleared outside the main transaction
        if (in_array($result['status'], ['ready', 'pending_category'], true)) {
            DB::table('kaspi_work_queue')
                ->where('sku', $payload['sku'])
                ->update(['parser_pending' => 0]);
        }

        return response()->json($result);
    }

    public function widgetCandidates(): JsonResponse
    {
        $candidates = DB::table('products as p')->where('p.source','!=','io')
            ->join('kaspi_work_queue as q', 'q.sku', '=', 'p.sku')
            ->where('q.widget_pending', 1)
            ->orderBy('p.sku')
            ->select('p.sku')
            ->get()
            ->map(fn ($row) => ['sku' => $row->sku])
            ->values();

        return response()->json(['candidates' => $candidates]);
    }

    public function storeWidgetResult(Request $request): JsonResponse
    {
        $p = $request->json()->all();

        if (!is_array($p)) {
            return response()->json(['error' => 'Unprocessable Entity'], 422);
        }

        // Require exactly these keys (order-independent, matching Python set check)
        $required = ['city_id', 'detail', 'partner_id', 'sku', 'status', 'url'];
        $actualKeys = array_keys($p);
        sort($actualKeys);
        if ($actualKeys !== $required) {
            return response()->json(['error' => 'Unprocessable Entity'], 422);
        }

        if(is_string($p['sku']) && DB::table('products')->where('sku',$p['sku'])->where('source','io')->exists()) return response()->json(['error'=>'Wrong source'],409);
        // ConvertEmptyStringsToNull global middleware converts '' to null for JSON requests;
        // normalize 'detail' back to empty string so is_string() check below passes.
        $p['detail'] = $p['detail'] ?? '';

        $sku    = $p['sku'];
        $status = $p['status'];
        $url    = $p['url'];

        if (!is_string($sku) || !$sku || $sku !== trim($sku)) {
            return response()->json(['error' => 'Unprocessable Entity'], 422);
        }

        if ($p['partner_id'] !== self::PARTNER_ID || $p['city_id'] !== self::CITY_ID) {
            return response()->json(['error' => 'Unprocessable Entity'], 422);
        }

        $validStatuses = [
            'resolved', 'not_found', 'ambiguous', 'identity_mismatch',
            'invalid_url', 'invalid_response', 'captcha', 'network_error',
            'timeout', 'widget_error',
        ];
        if (!in_array($status, $validStatuses, true)) {
            return response()->json(['error' => 'Unprocessable Entity'], 422);
        }

        if (!is_string($p['detail']) || mb_strlen($p['detail']) > 1500) {
            return response()->json(['error' => 'Unprocessable Entity'], 422);
        }

        if ($status === 'resolved') {
            try {
                $this->validateKaspiProductUrl($url);
            } catch (\InvalidArgumentException) {
                return response()->json(['error' => 'Unprocessable Entity'], 422);
            }
        } elseif ($url !== null) {
            return response()->json(['error' => 'Unprocessable Entity'], 422);
        }

        if (!DB::table('products')->where('sku', $sku)->exists()) {
            return response()->json(['error' => 'Not Found'], 404);
        }

        DB::transaction(function () use ($sku, $status, $url, $p) {
            $old      = DB::table('kaspi_lookup')->where('sku', $sku)->first();
            $frameUrl = $this->computeFrameUrl($sku);

            if ($old) {
                DB::table('kaspi_lookup')->where('sku', $sku)->update([
                    'partner_id' => self::PARTNER_ID,
                    'city_id'    => self::CITY_ID,
                    'status'     => $status,
                    'url'        => $url,
                    'detail'     => $p['detail'],
                    'frame_url'  => $frameUrl,
                    'checked_at' => now(),
                    'attempts'   => DB::raw('attempts + 1'),
                ]);
            } else {
                DB::table('kaspi_lookup')->insert([
                    'sku'        => $sku,
                    'partner_id' => self::PARTNER_ID,
                    'city_id'    => self::CITY_ID,
                    'status'     => $status,
                    'url'        => $url,
                    'detail'     => $p['detail'],
                    'frame_url'  => $frameUrl,
                    'checked_at' => now(),
                    'attempts'   => 1,
                ]);
            }

            $terminalStatuses = [
                'resolved', 'not_found', 'ambiguous',
                'identity_mismatch', 'invalid_url', 'widget_error',
            ];
            if (in_array($status, $terminalStatuses, true)) {
                DB::table('kaspi_work_queue')->where('sku', $sku)->update(['widget_pending' => 0]);
            }

            // New URL resolved → re-queue parser
            if ($status === 'resolved' && (!$old || $old->url !== $url)) {
                DB::table('kaspi_work_queue')->where('sku', $sku)->update(['parser_pending' => 1]);
            }
        });

        return response()->json(['sku' => $sku, 'status' => $status]);
    }

    // ─── store_payload (mirrors enrichment.store_payload) ───────────────────

    private function storePayload(array $payload): array
    {
        $allowed = [
            'sku', 'url', 'description', 'attributes', 'images',
            'breadcrumbs', 'category_path', 'status', 'detail', 'source_sha256',
        ];

        if (array_diff(array_keys($payload), $allowed)) {
            throw new \InvalidArgumentException('Unexpected payload fields');
        }

        $sku = $payload['sku'] ?? null;
        if (!is_string($sku) || !$sku || $sku !== trim($sku)) {
            throw new \InvalidArgumentException('Exact string SKU required');
        }

        if(DB::table('products')->where('sku',$sku)->where('source','io')->exists()) throw new \InvalidArgumentException('Wrong source');
        $url = $payload['url'] ?? null;
        $this->validateKaspiProductUrl($url);

        if (!in_array($payload['status'] ?? null, ['ready', 'pending_category', 'error'], true)) {
            throw new \InvalidArgumentException('Invalid status');
        }

        foreach (['description', 'detail', 'source_sha256'] as $key) {
            $val = $payload[$key] ?? '';
            if (!is_string($val) || mb_strlen($val) > 65000) {
                throw new \InvalidArgumentException("Invalid text: $key");
            }
        }

        $attrs = $payload['attributes'] ?? [];
        if (!is_array($attrs) || count($attrs) > 300) {
            throw new \InvalidArgumentException('Invalid attributes');
        }
        $cleanAttrs = [];
        foreach ($attrs as $a) {
            if (!is_array($a)) throw new \InvalidArgumentException('Invalid attribute');
            $aKeys = array_keys($a);
            sort($aKeys);
            if ($aKeys !== ['name', 'value']) throw new \InvalidArgumentException('Invalid attribute');
            if (!is_string($a['name']) || mb_strlen($a['name']) > 65000) throw new \InvalidArgumentException('Invalid attribute');
            if (!is_string($a['value']) || mb_strlen($a['value']) > 65000) throw new \InvalidArgumentException('Invalid attribute');
            $cleanAttrs[] = ['name' => $this->plain($a['name']), 'value' => $this->plain($a['value'])];
        }

        // Three cases: key absent → preserve, key=[] → preserve, key=[urls] → download locally
        $rawImages = array_key_exists('images', $payload) ? ($payload['images'] ?? []) : null;
        if ($rawImages !== null) {
            if (!is_array($rawImages) || count($rawImages) > 100) {
                throw new \InvalidArgumentException('Invalid images');
            }
            foreach ($rawImages as $imgUrl) {
                if (!is_string($imgUrl) || !$this->isValidImageUrl($imgUrl)) {
                    throw new \InvalidArgumentException('Invalid images');
                }
            }
            $rawImages = array_values(array_unique($rawImages));
        }

        $crumbs = $payload['breadcrumbs'] ?? [];
        $path   = $this->categoryPath($crumbs);

        if (($payload['category_path'] ?? []) !== $path) {
            throw new \InvalidArgumentException('Unconfirmed category path');
        }

        $state = ($payload['status'] === 'error') ? 'error' : ($path ? 'ready' : 'pending_category');
        if ($state === 'error') {
            $path   = [];
            $crumbs = [];
        }

        // Resolve images before opening the transaction — keep DB lock short.
        // Own-domain images (pre-uploaded via POST /api/media/images) are stored
        // as /media/images/{sha24}.ext paths and never re-downloaded.
        // CDN images are downloaded and converted to local webp via downloadAndLocalise().
        // Mixed arrays (some CDN, some own-domain) are rejected.
        $localPhotos = null;
        if (!empty($rawImages)) {
            $appHost  = parse_url(config('app.url', ''), PHP_URL_HOST) ?: 'localhost';
            $ownCount = 0;
            foreach ($rawImages as $rawImg) {
                if ((parse_url($rawImg, PHP_URL_HOST) ?? '') === $appHost) {
                    $ownCount++;
                }
            }
            if ($ownCount > 0 && $ownCount < count($rawImages)) {
                throw new \InvalidArgumentException('Mixed CDN and local image URLs');
            }
            if ($ownCount === count($rawImages)) {
                $localPhotos = array_values(array_map(
                    fn (string $url) => '/media/images/' . basename($url),
                    $rawImages
                ));
            } else {
                $localPhotos = $this->downloadAndLocalise($sku, $rawImages);
            }
        }

        $result = DB::transaction(function () use ($sku, $url, $payload, $cleanAttrs, $localPhotos, $path, $crumbs, $state) {
            $lookupUrl = DB::table('kaspi_lookup')
                ->where('sku', $sku)
                ->where('status', 'resolved')
                ->value('url');

            if ($lookupUrl === null || $lookupUrl !== $url) {
                throw new \InvalidArgumentException('SKU URL not confirmed or changed');
            }

            // A failed refresh must not erase previously obtained content
            if ($state === 'error') {
                $existingContent = DB::table('kaspi_content')
                    ->where('sku', $sku)
                    ->where('url', $url)
                    ->exists();
                if ($existingContent) {
                    return ['sku' => $sku, 'status' => 'error', 'category_path' => []];
                }
            }

            $contentData = [
                'url'                => $url,
                'description'        => $this->plain($payload['description'] ?? ''),
                'attributes_json'    => json_encode($cleanAttrs, JSON_UNESCAPED_UNICODE),
                'category_path_json' => json_encode($path, JSON_UNESCAPED_UNICODE),
                'breadcrumbs_json'   => json_encode($crumbs, JSON_UNESCAPED_UNICODE),
                'status'             => $state,
                'detail'             => $payload['detail'] ?? '',
                'source_sha256'      => $payload['source_sha256'] ?? '',
                'received_at'        => now(),
            ];

            // photos_json updated only when non-empty images were provided and downloaded
            if ($localPhotos !== null) {
                $contentData['photos_json'] = json_encode($localPhotos, JSON_UNESCAPED_UNICODE);
            }

            // Upsert without touching manual_description / manual_attributes_json / manual_photos_json
            if (DB::table('kaspi_content')->where('sku', $sku)->exists()) {
                DB::table('kaspi_content')->where('sku', $sku)->update($contentData);
            } else {
                // New rows need a default value for photos_json
                if (!isset($contentData['photos_json'])) {
                    $contentData['photos_json'] = '[]';
                }
                DB::table('kaspi_content')->insert(array_merge(['sku' => $sku], $contentData));
            }

            $this->rebuildTree();

            return ['sku' => $sku, 'status' => $state, 'category_path' => array_column($path, 'name')];
        });

        return $result;
    }

    // ─── rebuild_tree (mirrors enrichment.rebuild_tree) ─────────────────────

    private function rebuildTree(): void
    {
        // Category IDs are deterministic (SHA-256 of name path), so unchanged paths
        // will get the same IDs after rebuild — save overrides to restore them.
        $overrides = DB::table('kaspi_category_overrides')->get()->toArray();

        // Disable FK checks: self-referential kaspi_categories and CASCADE targets
        $this->setForeignKeyChecks(false);
        try {
            DB::table('kaspi_category_overrides')->delete();
            DB::table('product_kaspi_categories')->delete();
            DB::table('kaspi_categories')->delete();

            $rows = DB::table('kaspi_content as e')
                ->join('kaspi_lookup as k', function ($join) {
                    $join->on('k.sku', '=', 'e.sku')
                        ->on('k.url', '=', 'e.url')
                        ->where('k.status', 'resolved');
                })
                ->join('products as p', function ($join) {
                    $join->on('p.sku', '=', 'e.sku')->where('p.present', 1);
                })
                ->where('e.status', 'ready')
                ->select(['e.sku', 'e.category_path_json'])
                ->get();

            foreach ($rows as $row) {
                $path   = json_decode($row->category_path_json, true) ?? [];
                $names  = [];
                $parent = null;

                foreach ($path as $node) {
                    $names[] = $node['name'];
                    // Python json.dumps default separators use space after comma: ["A", "B"]
                    $json    = str_replace('","', '", "', json_encode($names, JSON_UNESCAPED_UNICODE));
                    $ident   = substr(hash('sha256', $json), 0, 24);
                    DB::table('kaspi_categories')->insertOrIgnore([
                        'id'        => $ident,
                        'parent_id' => $parent,
                        'name'      => $node['name'],
                        'path'      => implode(' / ', $names),
                        'source_id' => $node['id'],
                    ]);
                    $parent = $ident;
                }

                if ($parent !== null) {
                    DB::table('product_kaspi_categories')->insert([
                        'sku'         => $row->sku,
                        'category_id' => $parent,
                    ]);
                }
            }
        } finally {
            $this->setForeignKeyChecks(true);
        }

        // Restore overrides for categories whose IDs survived the rebuild
        if ($overrides) {
            $existingIds = DB::table('kaspi_categories')->pluck('id')->flip()->toArray();
            foreach ($overrides as $override) {
                if (isset($existingIds[$override->category_id])) {
                    DB::table('kaspi_category_overrides')->insertOrIgnore((array) $override);
                }
            }
        }
    }

    // ─── category_path (mirrors enrichment.category_path) ───────────────────

    private function categoryPath(mixed $breadcrumbs): array
    {
        if (!is_array($breadcrumbs) || count($breadcrumbs) < 2 || count($breadcrumbs) > 30) {
            return [];
        }
        if (($breadcrumbs[0]['name'] ?? null) !== 'Kaspi Магазин') return [];
        if (($breadcrumbs[0]['url'] ?? null) !== '/shop/c/categories/') return [];

        foreach (array_slice($breadcrumbs, 1) as $node) {
            if (!is_array($node)) return [];
            foreach (['id', 'name', 'url'] as $key) {
                if (!isset($node[$key]) || !is_string($node[$key]) || !trim($node[$key])) return [];
            }
            if ($this->plain($node['name']) !== $node['name']) return [];
            if (!str_starts_with($node['url'], '/shop/c/') || !str_ends_with($node['url'], '/')) return [];
        }

        $nodes = array_slice($breadcrumbs, 1);
        $ids   = array_column($nodes, 'id');
        if (count(array_unique($ids)) !== count($ids)) return [];

        return $nodes;
    }

    // ─── Validation helpers ──────────────────────────────────────────────────

    private function validateKaspiProductUrl(mixed $url): void
    {
        if (!is_string($url)) throw new \InvalidArgumentException('Invalid product URL');
        $parsed = parse_url($url);
        if (!$parsed
            || ($parsed['scheme'] ?? '') !== 'https'
            || ($parsed['host'] ?? '') !== 'kaspi.kz'
            || !empty($parsed['query'])
            || !empty($parsed['fragment'])) {
            throw new \InvalidArgumentException('Invalid product URL');
        }
        if (!preg_match('#^/shop/p/[^/]+-\d+/$#', $parsed['path'] ?? '')) {
            throw new \InvalidArgumentException('Invalid product URL');
        }
    }

    private function isValidImageUrl(string $url): bool
    {
        $parsed = parse_url($url);
        if (!isset($parsed['scheme'], $parsed['host'], $parsed['path'])) {
            return false;
        }
        // Kaspi CDN images
        if ($parsed['scheme'] === 'https'
            && $parsed['host'] === 'resources.cdn-kaspi.kz'
            && str_starts_with($parsed['path'], '/img/')
            && empty($parsed['query'])
            && empty($parsed['fragment'])) {
            return true;
        }
        // Pre-uploaded own-domain images (uploaded via POST /api/media/images)
        $appHost = parse_url(config('app.url', ''), PHP_URL_HOST) ?: 'localhost';
        if ($parsed['host'] === $appHost
            && in_array($parsed['scheme'] ?? '', ['http', 'https'], true)
            && preg_match('#^/media/images/[a-f0-9]{24}\.(jpg|jpeg|png|webp|gif)$#', $parsed['path'] ?? '')
            && empty($parsed['query'])
            && empty($parsed['fragment'])) {
            return true;
        }
        return false;
    }

    private function computeFrameUrl(string $sku): string
    {
        return self::FRAME_BASE . '?' . http_build_query([
            'merchantSku'  => $sku,
            'merchantCode' => self::PARTNER_ID,
            'city'         => self::CITY_ID,
            'template'     => 'button',
            'style'        => 'desktop',
        ]);
    }

    private function setForeignKeyChecks(bool $on): void
    {
        match (DB::getDriverName()) {
            'mysql', 'mariadb' => DB::statement($on ? 'SET FOREIGN_KEY_CHECKS=1' : 'SET FOREIGN_KEY_CHECKS=0'),
            'sqlite'           => DB::statement($on ? 'PRAGMA foreign_keys=ON' : 'PRAGMA foreign_keys=OFF'),
            default            => null,
        };
    }

    // ─── Local image storage ─────────────────────────────────────────────────

    private function downloadAndLocalise(string $sku, array $cdnUrls): ?array
    {
        if (empty($cdnUrls)) {
            return null;
        }

        $slug     = substr(sha1($sku), 0, 16);
        $largeDir = storage_path("app/public/product-media/{$slug}/large");

        if (!is_dir($largeDir) && !@mkdir($largeDir, 0755, true) && !is_dir($largeDir)) {
            return null;
        }

        // Hash-addressed filenames: sha256(cdn_url)[:16].webp
        //  - Same CDN URL → same hash → idempotent re-runs, no extra HTTP requests.
        //  - New CDN URL (after a Kaspi binding change) → different hash → new filename
        //    → browser cache automatically busted without any extra headers.
        // Strategy: download ALL new images to .tmp first; rename atomically only after
        // every file is confirmed good; prune old hashes last. On any failure the old
        // .webp files are untouched and null is returned so photos_json is preserved.
        $plan     = [];
        $tmpFiles = [];

        foreach ($cdnUrls as $url) {
            $hash   = substr(hash('sha256', $url), 0, 16);
            $final  = "{$largeDir}/{$hash}.webp";
            $plan[] = [
                'cdn'    => $url,
                'final'  => $final,
                'tmp'    => "{$largeDir}/{$hash}.webp.tmp",
                'public' => "/storage/product-media/{$slug}/large/{$hash}.webp",
                'cached' => file_exists($final),
            ];
        }

        // Download non-cached files to .tmp — existing .webp files stay untouched
        foreach ($plan as $item) {
            if ($item['cached']) {
                continue;
            }
            $raw = $this->downloadImage($item['cdn']);
            if ($raw === null || strlen($raw) > 10_000_000) {
                foreach ($tmpFiles as $f) { @unlink($f); }
                return null;
            }
            if (!$this->saveAsWebP($raw, $item['tmp'], 1200, 85)) {
                foreach ($tmpFiles as $f) { @unlink($f); }
                return null;
            }
            $tmpFiles[] = $item['tmp'];
        }

        // Atomic rename .tmp → .webp; abort on failure, keeping old files intact
        foreach ($plan as $item) {
            if ($item['cached']) {
                continue;
            }
            if (!rename($item['tmp'], $item['final'])) {
                foreach ($tmpFiles as $f) { @unlink($f); }
                return null;
            }
        }

        // Prune stale files (from previous Kaspi Product ID) — only after all new
        // files are confirmed on disk
        $keepPaths = array_column($plan, 'final');
        foreach (glob("{$largeDir}/*.webp") ?: [] as $existing) {
            if (!in_array($existing, $keepPaths, true)) {
                @unlink($existing);
            }
        }

        return array_column($plan, 'public');
    }

    private function downloadImage(string $url): ?string
    {
        try {
            $response = \Illuminate\Support\Facades\Http::timeout(30)
                ->withUserAgent('NetBazar-Pipeline/1.0')
                ->withHeaders(['Accept' => 'image/*'])
                ->get($url);

            if (!$response->successful()) {
                return null;
            }
            $body = $response->body();
            return ($body !== '') ? $body : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function saveAsWebP(string $raw, string $outPath, int $maxDim, int $quality): bool
    {
        $img = @imagecreatefromstring($raw);
        if ($img === false) {
            return false;
        }

        $origW = imagesx($img);
        $origH = imagesy($img);

        if ($origW > $maxDim || $origH > $maxDim) {
            $ratio  = min($maxDim / $origW, $maxDim / $origH);
            $newW   = (int) round($origW * $ratio);
            $newH   = (int) round($origH * $ratio);
            $canvas = imagecreatetruecolor($newW, $newH);
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagecopyresampled($canvas, $img, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
            imagedestroy($img);
            $img = $canvas;
        }

        $ok = @imagewebp($img, $outPath, $quality);
        imagedestroy($img);

        return $ok && file_exists($outPath) && filesize($outPath) > 0;
    }

    // plain() mirrors enrichment.plain(): strip HTML tags, normalize whitespace
    private function plain(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/<(br|p|div|li)(\s[^>]*)?\/?>/iu', "\n", $value) ?? $value;
        $value = preg_replace('#</(p|div|li)>#iu', "\n", $value) ?? $value;
        $value = strip_tags($value);
        $lines = explode("\n", $value);
        $lines = array_map(
            fn ($line) => implode(' ', array_filter(preg_split('/\s+/u', $line) ?: [])),
            $lines
        );
        $lines = array_values(array_filter($lines, fn ($line) => $line !== ''));
        return implode("\n", $lines);
    }
}
