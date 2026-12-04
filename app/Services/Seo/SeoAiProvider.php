<?php

namespace App\Services\Seo;

interface SeoAiProvider
{
    /**
     * Generate SEO content for a single product.
     *
     * @param array $productData  Keys: name, sku, brand, category, category_path,
     *   manual_categories, description, editorial_description, existing_seo, attributes
     * @return array{seo_title:string, meta_description:string, h1:string,
     *   editorial_description:string, primary_keyword:string, secondary_keywords:string[],
     *   search_intent:string, warnings:string[], missing_information:string[]}
     */
    public function generateProductSeo(array $productData): array;

    /**
     * Generate SEO content for a category page.
     *
     * @param array $categoryData  Keys: name, path, product_count, sample_products
     * @return array{seo_title:string, meta_description:string, h1:string,
     *   editorial_description:string, primary_keyword:string, secondary_keywords:string[],
     *   search_intent:string, warnings:string[], missing_information:string[]}
     */
    public function generateCategorySeo(array $categoryData): array;
}
