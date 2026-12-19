<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    /**
     * Insert a minimal valid product row for testing.
     * Uses insertOrIgnore so the same SKU can appear in multiple tests with RefreshDatabase.
     */
    protected function insertProduct(string $sku, array $overrides = []): void
    {
        static $catSeeded = false;
        if (!$catSeeded) {
            DB::table('source_categories')->insertOrIgnore([
                'id' => 'test-cat-seo06', 'name' => 'Test', 'path' => 'Test', 'parent_id' => null,
            ]);
            $catSeeded = false; // RefreshDatabase resets per test
        }
        DB::table('source_categories')->insertOrIgnore([
            'id' => 'test-cat-seo06', 'name' => 'Test', 'path' => 'Test', 'parent_id' => null,
        ]);
        DB::table('products')->insertOrIgnore(array_merge([
            'sku'                  => $sku,
            'source_offer_id'      => 'offer-' . $sku,
            'name'                 => 'Product ' . $sku,
            'brand'                => 'BrandTest',
            'price_kzt'            => '1000',
            'quantity'             => 5,
            'available'            => 1,
            'source_category_id'   => 'test-cat-seo06',
            'source_category_path' => 'Test',
            'source_description'   => '',
            'source_photos_json'   => '[]',
            'present'              => 1,
            'url_slug'             => strtolower(str_replace(['_', ' '], '-', $sku)),
            'last_imported_at'     => now(),
        ], $overrides));
    }
}
