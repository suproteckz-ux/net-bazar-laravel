<?php

namespace App\Services\Seo;

interface SeoAiProvider
{
    /**
     * Generate SEO content for a single product.
     *
     * @param array         $productData  Keys: name, sku, brand, category, category_path,
     *   manual_categories, description, editorial_description, existing_seo, attributes
     * @param \Closure|null $cancelCheck  Optional closure — called before each API attempt.
     *   If it returns true, throws BatchCancelledException.
     * @return array{seo_title:string, meta_description:string, h1:string,
     *   editorial_description:string, primary_keyword:string, secondary_keywords:string[],
     *   search_intent:string, warnings:string[], missing_information:string[]}
     */
    public function generateProductSeo(array $productData, ?\Closure $cancelCheck = null): array;

    /**
     * Generate SEO content for a category page.
     *
     * @param array         $categoryData  Keys: name, path, product_count, sample_products,
     *   top_brands, price_min_kzt, price_max_kzt, subcategories
     * @param \Closure|null $cancelCheck   Optional closure — called before each API attempt.
     * @return array{seo_title:string, meta_description:string, h1:string,
     *   editorial_description:string, primary_keyword:string, secondary_keywords:string[],
     *   search_intent:string, warnings:string[], missing_information:string[]}
     */
    public function generateCategorySeo(array $categoryData, ?\Closure $cancelCheck = null): array;
}
