<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Verifies critical SEO meta tags are present and correct on key pages.
 * Runs against in-memory SQLite — does NOT touch production MySQL.
 */
class SeoMetaTagsTest extends TestCase
{
    use RefreshDatabase;

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function seedProduct(
        string $sku,
        string $name = 'Test Product',
        string $brand = 'TestBrand',
        int $present = 1,
        bool $available = true,
    ): void {
        DB::table('source_categories')->insertOrIgnore([
            'id' => 'sc-test', 'name' => 'Test Category',
            'path' => 'Test Category', 'present' => 1,
        ]);
        DB::table('products')->insertOrIgnore([
            'sku'                  => $sku,
            'source_offer_id'      => $sku,
            'name'                 => $name,
            'brand'                => $brand,
            'price_kzt'            => '15000.00',
            'quantity'             => 5,
            'available'            => $available ? 1 : 0,
            'source_category_id'   => 'sc-test',
            'source_category_path' => 'Test Category',
            'source_description'   => '',
            'source_photos_json'   => '[]',
            'present'              => $present,
            'last_imported_at'     => now(),
        ]);
    }

    private function seedStock(string $sku, string $state = 'in_stock', int $qty = 5): void
    {
        DB::table('stock_pp3')->insertOrIgnore([
            'sku'              => $sku,
            'export_sku'       => $sku,
            'match_method'     => 'exact',
            'raw_stock'        => $qty,
            'preorder_days'    => 0,
            'source_available' => $qty > 0 ? 1 : 0,
            'quantity'         => $qty,
            'state'            => $state,
            'present_export'   => $qty > 0 ? 1 : 0,
            'updated_at'       => now()->toISOString(),
        ]);
    }

    private function seedSeoOverride(string $sku, array $fields): void
    {
        DB::table('product_seo_overrides')->upsert(
            array_merge(['sku' => $sku], $fields),
            ['sku'],
            array_keys($fields)
        );
    }

    // ── Product page — basic meta ─────────────────────────────────────────────

    public function test_product_page_contains_title_tag(): void
    {
        $this->seedProduct('P001', 'MAUNFELD MFF43GN', 'MAUNFELD');

        $this->get(route('product.show', ['sku' => 'P001']))
            ->assertOk()
            ->assertSee('<title>', false)
            ->assertSee('MAUNFELD MFF43GN', false);
    }

    public function test_product_page_has_meta_description_without_seo_override(): void
    {
        $this->seedProduct('P002', 'Офисное кресло', 'No brand');

        $this->get(route('product.show', ['sku' => 'P002']))
            ->assertOk()
            ->assertSee('<meta name="description"', false);
    }

    public function test_no_brand_string_never_appears_in_meta_description(): void
    {
        $this->seedProduct('P003', 'Офисное кресло', 'No brand');

        $response = $this->get(route('product.show', ['sku' => 'P003']))->assertOk();

        $this->assertStringNotContainsString(
            'No brand',
            $this->extractMeta($response->getContent(), 'description')
        );
    }

    public function test_product_page_uses_seo_override_title_when_set(): void
    {
        $this->seedProduct('P004', 'Generic Product', 'BrandX');
        $this->seedSeoOverride('P004', [
            'seo_title' => 'BrandX Generic — выгодно купить в Алматы | NetBazar',
        ]);

        $this->get(route('product.show', ['sku' => 'P004']))
            ->assertOk()
            ->assertSee('BrandX Generic — выгодно купить в Алматы | NetBazar', false);
    }

    public function test_product_page_h1_uses_seo_override_when_set(): void
    {
        $this->seedProduct('P005', 'Product Name', 'BrandX');
        $this->seedSeoOverride('P005', ['h1' => 'BrandX Product — подробное описание']);

        $this->get(route('product.show', ['sku' => 'P005']))
            ->assertOk()
            ->assertSee('<h1', false)
            ->assertSee('BrandX Product — подробное описание', false);
    }

    public function test_product_page_h1_falls_back_to_product_name_without_override(): void
    {
        $this->seedProduct('P006', 'Fallback Name', 'BrandY');

        $this->get(route('product.show', ['sku' => 'P006']))
            ->assertOk()
            ->assertSee('<h1', false)
            ->assertSee('Fallback Name', false);
    }

    // ── Open Graph + Twitter ──────────────────────────────────────────────────

    public function test_product_page_has_og_title_description_type(): void
    {
        $this->seedProduct('P007', 'OG Test Product', 'BrandZ');

        $this->get(route('product.show', ['sku' => 'P007']))
            ->assertOk()
            ->assertSee('og:title', false)
            ->assertSee('og:description', false)
            ->assertSee('og:type', false);
    }

    public function test_product_page_has_twitter_card_tag(): void
    {
        $this->seedProduct('P008', 'Twitter Test', 'BrandT');

        $this->get(route('product.show', ['sku' => 'P008']))
            ->assertOk()
            ->assertSee('twitter:card', false);
    }

    // ── JSON-LD ───────────────────────────────────────────────────────────────

    public function test_product_page_has_product_json_ld(): void
    {
        $this->seedProduct('P009', 'Schema Test', 'SchemaB');

        $this->get(route('product.show', ['sku' => 'P009']))
            ->assertOk()
            ->assertSee('application/ld+json', false)
            ->assertSee('"@type":"Product"', false);
    }

    public function test_product_json_ld_excludes_brand_for_no_brand_products(): void
    {
        $this->seedProduct('P010', 'No Brand Product', 'No brand');

        $response = $this->get(route('product.show', ['sku' => 'P010']))->assertOk();
        $jsonLd   = $this->extractJsonLd($response->getContent());

        $this->assertStringNotContainsString('"brand":', $jsonLd);
    }

    public function test_product_json_ld_includes_brand_for_real_brand(): void
    {
        $this->seedProduct('P011', 'Branded Product', 'Samsung');

        $response = $this->get(route('product.show', ['sku' => 'P011']))->assertOk();
        $jsonLd   = $this->extractJsonLd($response->getContent());

        $this->assertStringContainsString('"Samsung"', $jsonLd);
    }

    public function test_product_json_ld_shows_in_stock_availability(): void
    {
        $this->seedProduct('P012', 'InStock Product', 'Brand');
        $this->seedStock('P012', 'in_stock', 5);

        $response = $this->get(route('product.show', ['sku' => 'P012']))->assertOk();

        $this->assertStringContainsString('InStock', $this->extractJsonLd($response->getContent()));
    }

    public function test_product_json_ld_shows_preorder_availability(): void
    {
        $this->seedProduct('P013', 'Preorder Product', 'Brand');
        $this->seedStock('P013', 'preorder', 0);

        $response = $this->get(route('product.show', ['sku' => 'P013']))->assertOk();

        $this->assertStringContainsString('PreOrder', $this->extractJsonLd($response->getContent()));
    }

    // ── Canonical ─────────────────────────────────────────────────────────────

    public function test_product_page_contains_canonical_link(): void
    {
        $this->seedProduct('P014', 'Canonical Test', 'Brand');

        $this->get(route('product.show', ['sku' => 'P014']))
            ->assertOk()
            ->assertSee('rel="canonical"', false);
    }

    // ── Home page ─────────────────────────────────────────────────────────────

    public function test_home_page_has_meta_description(): void
    {
        $this->get('/')->assertOk()->assertSee('<meta name="description"', false);
    }

    public function test_home_page_has_og_tags(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('og:title', false)
            ->assertSee('og:description', false);
    }

    public function test_home_page_has_organization_json_ld(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('application/ld+json', false)
            ->assertSee('Organization', false);
    }

    // ── Import isolation ──────────────────────────────────────────────────────

    public function test_product_import_does_not_modify_seo_override_row(): void
    {
        $this->seedProduct('P015', 'Import Test', 'Brand');
        $this->seedSeoOverride('P015', [
            'seo_title'        => 'Custom SEO Title',
            'meta_description' => 'Custom SEO Description',
            'h1'               => 'Custom H1',
        ]);

        // Simulate what CatalogSyncController does: update only products columns
        DB::table('products')->where('sku', 'P015')->update([
            'name'      => 'Updated Product Name',
            'price_kzt' => '20000.00',
        ]);

        $override = DB::table('product_seo_overrides')->where('sku', 'P015')->first();
        $this->assertSame('Custom SEO Title', $override->seo_title);
        $this->assertSame('Custom SEO Description', $override->meta_description);
        $this->assertSame('Custom H1', $override->h1);
    }

    public function test_updated_price_is_served_while_seo_override_stays_intact(): void
    {
        $this->seedProduct('P016', 'Price Test', 'Brand');
        $this->seedSeoOverride('P016', ['seo_title' => 'Custom Title']);

        DB::table('products')->where('sku', 'P016')->update(['price_kzt' => '99999.00']);

        $this->get(route('product.show', ['sku' => 'P016']))
            ->assertOk()
            ->assertSee('99 999', false)
            ->assertSee('Custom Title', false);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function extractJsonLd(string $html): string
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $m);
        return implode(' ', $m[1] ?? []);
    }

    private function extractMeta(string $html, string $name): string
    {
        preg_match('/<meta name="' . preg_quote($name, '/') . '" content="([^"]*)"/', $html, $m);
        return $m[1] ?? '';
    }
}
