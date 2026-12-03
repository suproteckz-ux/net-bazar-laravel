<?php

namespace App\Services\Seo;

use App\Models\ProductSeoOverride;
use App\Models\SeoRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SeoGenerationService
{
    public function __construct(private SeoAiProvider $ai) {}

    /**
     * Generate and persist SEO for a single product SKU.
     * Does NOT auto-publish — sets status='draft' for human review.
     *
     * @throws \RuntimeException if generation fails
     */
    public function generateForSku(string $sku, bool $overwritePublished = false): ProductSeoOverride
    {
        $product = DB::table('products as p')
            ->leftJoin('kaspi_content as kc', 'kc.sku', '=', 'p.sku')
            ->where('p.sku', $sku)
            ->select(
                'p.sku', 'p.name', 'p.brand',
                'kc.description as kaspi_description',
                'kc.attributes_json',
            )
            ->first();

        if (!$product) {
            throw new \RuntimeException("Product not found: {$sku}");
        }

        $existing = ProductSeoOverride::find($sku);

        // Don't overwrite published manual content unless explicitly requested
        if ($existing && $existing->status === 'published' && !$existing->ai_generated && !$overwritePublished) {
            throw new \RuntimeException("SKU {$sku} has published manual SEO; pass overwritePublished=true to regenerate.");
        }

        // Build category name
        $categoryName = DB::table('product_kaspi_categories as pkc')
            ->join('kaspi_categories as kc', 'kc.id', '=', 'pkc.category_id')
            ->where('pkc.sku', $sku)
            ->orderByRaw('LENGTH(kc.path) DESC')
            ->value('kc.name') ?? '';

        $productData = [
            'name'        => $product->name,
            'sku'         => $product->sku,
            'brand'       => $product->brand,
            'category'    => $categoryName,
            'description' => $product->kaspi_description,
            'attributes'  => $this->parseAttributes($product->attributes_json),
        ];

        $result = $this->ai->generateProductSeo($productData);

        $override = ProductSeoOverride::updateOrCreate(
            ['sku' => $sku],
            [
                'seo_title'        => $result['seo_title'],
                'meta_description' => $result['meta_description'],
                'h1'               => $result['h1'],
                'status'           => 'draft',
                'ai_generated'     => true,
                'ai_model'         => config('seo.ai.model'),
                'generated_at'     => now(),
            ]
        );

        // Record revision
        foreach (['seo_title', 'meta_description', 'h1'] as $field) {
            SeoRevision::record(
                entityType: 'product',
                entityId:   $sku,
                field:      $field,
                oldValue:   $existing?->$field,
                newValue:   $override->$field,
                source:     'ai',
                aiModel:    config('seo.ai.model'),
                status:     'draft',
            );
        }

        if (!empty($result['warnings'])) {
            Log::info("SEO generation warnings for {$sku}", $result['warnings']);
        }

        return $override;
    }

    /**
     * Generate SEO for a batch of SKUs.
     * Returns ['success' => [...], 'failed' => [sku => error_message, ...]]
     */
    public function generateBatch(array $skus, bool $overwritePublished = false): array
    {
        $costLimit = config('seo.cost_limit_usd', 0);
        $success   = [];
        $failed    = [];

        foreach ($skus as $sku) {
            // Check cost limit before each request
            if ($costLimit > 0) {
                $approxCost = $this->estimatedCostUsd(count($success));
                if ($approxCost >= $costLimit) {
                    $failed[$sku] = 'Cost limit reached (' . $costLimit . ' USD)';
                    continue;
                }
            }

            try {
                $success[] = $sku;
                $this->generateForSku($sku, $overwritePublished);
            } catch (\Throwable $e) {
                array_pop($success);
                $failed[$sku] = $e->getMessage();
                Log::warning("SEO batch: failed for {$sku}", ['error' => $e->getMessage()]);
            }
        }

        return ['success' => $success, 'failed' => $failed];
    }

    private function estimatedCostUsd(int $completedCount): float
    {
        // Very rough estimate: gpt-4o-mini ≈ $0.0003 per product request
        return $completedCount * 0.0003;
    }

    private function parseAttributes(?string $json): array
    {
        if (empty($json) || $json === '[]' || $json === '{}') {
            return [];
        }
        $data = json_decode($json, true);
        return is_array($data) ? $data : [];
    }
}
