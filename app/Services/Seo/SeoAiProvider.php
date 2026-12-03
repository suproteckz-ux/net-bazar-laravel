<?php

namespace App\Services\Seo;

interface SeoAiProvider
{
    /**
     * Generate SEO content for a single product.
     *
     * @param array $productData  Sanitised product context (name, brand, sku, category, etc.)
     * @return array{
     *     seo_title: string,
     *     meta_description: string,
     *     h1: string,
     *     editorial_description: string,
     *     primary_keyword: string,
     *     secondary_keywords: string[],
     *     warnings: string[],
     * }
     */
    public function generateProductSeo(array $productData): array;
}
