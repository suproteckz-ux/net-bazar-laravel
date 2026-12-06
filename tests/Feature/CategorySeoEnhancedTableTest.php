<?php

namespace Tests\Feature;

use App\Models\KaspiCategoryOverride;
use App\Models\SeoAiSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Tests for NB-SEO-07 enhanced category table and new settings.
 * Verifies that model columns, migrations, and filter logic work correctly.
 */
class CategorySeoEnhancedTableTest extends TestCase
{
    use RefreshDatabase;

    private function seedCategory(string $id, string $name): void
    {
        DB::table('kaspi_categories')->insertOrIgnore([
            'id'        => $id,
            'name'      => $name,
            'path'      => $name,
            'source_id' => $id,
        ]);
    }

    // ─── KaspiCategoryOverride new columns ──────────────────────────────────

    public function test_category_override_stores_ai_warnings(): void
    {
        $this->seedCategory('cat-m-01', 'Тест');
        $override = KaspiCategoryOverride::create([
            'category_id' => 'cat-m-01',
            'ai_warnings' => ['Предупреждение 1', 'Предупреждение 2'],
        ]);

        $fresh = KaspiCategoryOverride::where('category_id', 'cat-m-01')->first();
        $this->assertIsArray($fresh->ai_warnings);
        $this->assertCount(2, $fresh->ai_warnings);
        $this->assertContains('Предупреждение 1', $fresh->ai_warnings);
    }

    public function test_category_override_stores_ai_missing_info(): void
    {
        $this->seedCategory('cat-m-02', 'Тест2');
        KaspiCategoryOverride::create([
            'category_id'    => 'cat-m-02',
            'ai_missing_info' => ['Не хватает описания', 'Нет изображений'],
        ]);

        $fresh = KaspiCategoryOverride::where('category_id', 'cat-m-02')->first();
        $this->assertIsArray($fresh->ai_missing_info);
        $this->assertCount(2, $fresh->ai_missing_info);
    }

    public function test_category_override_stores_has_blocking_warnings(): void
    {
        $this->seedCategory('cat-m-03', 'Тест3');
        KaspiCategoryOverride::create([
            'category_id'           => 'cat-m-03',
            'has_blocking_warnings' => true,
        ]);

        $fresh = KaspiCategoryOverride::where('category_id', 'cat-m-03')->first();
        $this->assertTrue($fresh->has_blocking_warnings);
    }

    public function test_category_override_has_blocking_warnings_defaults_false(): void
    {
        $this->seedCategory('cat-m-04', 'Тест4');
        KaspiCategoryOverride::create([
            'category_id' => 'cat-m-04',
        ]);

        $fresh = KaspiCategoryOverride::where('category_id', 'cat-m-04')->first();
        $this->assertFalse($fresh->has_blocking_warnings);
    }

    public function test_category_override_null_warnings_acceptable(): void
    {
        $this->seedCategory('cat-m-05', 'Тест5');
        KaspiCategoryOverride::create([
            'category_id' => 'cat-m-05',
            'ai_warnings' => null,
        ]);

        $fresh = KaspiCategoryOverride::where('category_id', 'cat-m-05')->first();
        $this->assertNull($fresh->ai_warnings);
    }

    // ─── SeoAiSetting new column ─────────────────────────────────────────────

    public function test_seo_ai_setting_has_auto_publish_categories_field(): void
    {
        $setting = SeoAiSetting::current();
        $this->assertFalse((bool) $setting->auto_publish_categories_on_success, 'Default must be false');
    }

    public function test_seo_ai_setting_auto_publish_categories_can_be_enabled(): void
    {
        $setting = SeoAiSetting::current();
        $setting->auto_publish_categories_on_success = true;
        $setting->save();

        $fresh = SeoAiSetting::find($setting->id);
        $this->assertTrue((bool) $fresh->auto_publish_categories_on_success);
    }

    public function test_seo_ai_setting_category_flag_independent_from_product_flag(): void
    {
        $setting = SeoAiSetting::current();
        $setting->auto_publish_on_success            = true;
        $setting->auto_publish_categories_on_success = false;
        $setting->save();

        $fresh = SeoAiSetting::find($setting->id);
        $this->assertTrue((bool) $fresh->auto_publish_on_success);
        $this->assertFalse((bool) $fresh->auto_publish_categories_on_success);
    }

    // ─── SeoProductResource "none warnings" filter correctness ───────────────

    public function test_warnings_none_filter_does_not_include_records_with_warnings(): void
    {
        // Record with non-blocking warning should NOT appear in "none" filter
        DB::table('source_categories')->insertOrIgnore([
            'id' => 'sc-warn-test', 'name' => 'Test', 'path' => 'Test', 'present' => 1,
        ]);
        DB::table('products')->insertOrIgnore([
            'sku'                  => 'WARN-FILTER-01',
            'source_offer_id'      => 'WARN-FILTER-01',
            'name'                 => 'Product With Warning',
            'brand'                => 'BrandX',
            'price_kzt'            => '1000.00',
            'quantity'             => 1,
            'available'            => 1,
            'source_category_id'   => 'sc-warn-test',
            'source_category_path' => 'Test',
            'source_description'   => '',
            'source_photos_json'   => '[]',
            'present'              => 1,
        ]);
        DB::table('product_seo_overrides')->insert([
            'sku'                   => 'WARN-FILTER-01',
            'seo_title'             => 'Title',
            'meta_description'      => 'Desc',
            'h1'                    => 'H1',
            'status'                => 'draft',
            'ai_generated'          => true,
            'ai_warnings'           => json_encode(['Не хватает данных о размере']),
            'has_blocking_warnings' => false,
        ]);

        // "none" filter: should NOT match WARN-FILTER-01 (has non-empty warnings)
        $count = DB::table('product_seo_overrides')
            ->where('has_blocking_warnings', false)
            ->where(fn ($q) =>
                $q->whereNull('ai_warnings')
                  ->orWhereIn('ai_warnings', ['null', '[]', '""', ''])
            )
            ->where('sku', 'WARN-FILTER-01')
            ->count();

        $this->assertSame(0, $count, 'Record with non-empty warnings should not appear in "none" filter');
    }

    public function test_warnings_none_filter_includes_records_with_null_warnings(): void
    {
        DB::table('source_categories')->insertOrIgnore([
            'id' => 'sc-warn-test', 'name' => 'Test', 'path' => 'Test', 'present' => 1,
        ]);
        DB::table('products')->insertOrIgnore([
            'sku'                  => 'WARN-FILTER-02',
            'source_offer_id'      => 'WARN-FILTER-02',
            'name'                 => 'Clean Product',
            'brand'                => 'BrandY',
            'price_kzt'            => '2000.00',
            'quantity'             => 1,
            'available'            => 1,
            'source_category_id'   => 'sc-warn-test',
            'source_category_path' => 'Test',
            'source_description'   => '',
            'source_photos_json'   => '[]',
            'present'              => 1,
        ]);
        DB::table('product_seo_overrides')->insert([
            'sku'                   => 'WARN-FILTER-02',
            'seo_title'             => 'Title',
            'meta_description'      => 'Desc',
            'h1'                    => 'H1',
            'status'                => 'draft',
            'ai_generated'          => true,
            'ai_warnings'           => null,
            'has_blocking_warnings' => false,
        ]);

        $count = DB::table('product_seo_overrides')
            ->where('has_blocking_warnings', false)
            ->where(fn ($q) =>
                $q->whereNull('ai_warnings')
                  ->orWhereIn('ai_warnings', ['null', '[]', '""', ''])
            )
            ->where('sku', 'WARN-FILTER-02')
            ->count();

        $this->assertSame(1, $count, 'Record with null warnings should appear in "none" filter');
    }
}
