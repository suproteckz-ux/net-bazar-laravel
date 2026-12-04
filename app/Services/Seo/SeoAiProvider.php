<?php

namespace App\Services\Seo;

interface SeoAiProvider
{
    /**
     * Generate SEO content for a single product.
     *
     * @param array $productData  Sanitised product context. Keys:
     *   name, sku, brand, category, category_path, description,
     *   editorial_description, existing_seo, attributes
     *
     * @return array{
     *   seo_title: string,
     *   meta_description: string,
     *   h1: string,
     *   editorial_description: string,
     *   primary_keyword: string,
     *   secondary_keywords: string[],
     *   search_intent: string,
     *   warnings: string[],
     * }
     */
    public function generateProductSeo(array $productData): array;
}
