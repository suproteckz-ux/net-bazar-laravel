<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StorefrontFiltersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('source_categories')->insert(['id'=>'ux', 'name'=>'UX', 'path'=>'UX']);
        DB::table('manual_categories')->insert(['id'=>901, 'slug'=>'ux', 'name'=>'Category']);
        foreach ([['Zulu', 950, 1, 'Test'], ['Alpha', 11000, 1, 'Test'], ['Beta', 2000, 0, 'Other']] as [$name,$price,$qty,$brand]) {
            DB::table('products')->insert([
                'sku'=>'UX-'.$name, 'source_offer_id'=>$name, 'name'=>'Item '.$name, 'brand'=>$brand,
                'price_kzt'=>(string)$price, 'quantity'=>$qty, 'available'=>$qty,
                'source_category_id'=>'ux', 'source_category_path'=>'UX', 'source_description'=>'',
                'source_photos_json'=>'[]', 'present'=>1, 'last_imported_at'=>now(),
            ]);
            DB::table('product_manual_categories')->insert(['sku'=>'UX-'.$name,'manual_category_id'=>901]);
        }
    }

    public function test_prices_and_stock_are_filtered_before_pagination(): void
    {
        foreach (['/catalog', '/category/ux'] as $url) {
            $this->get($url)->assertOk()->assertHeaderMissing('X-Robots-Tag');
            $this->get($url.'?sort=cheap')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow')
                ->assertSeeInOrder(['Item Zulu', 'Item Beta', 'Item Alpha']);
            $this->get($url.'?sort=expensive')->assertSeeInOrder(['Item Alpha', 'Item Beta', 'Item Zulu']);
            $this->get($url.'?sort=name')->assertSeeInOrder(['Item Alpha', 'Item Beta', 'Item Zulu']);
            $this->get($url.'?sort=stock')->assertSeeInOrder(['Item Alpha', 'Item Zulu', 'Item Beta']);
            $this->get($url.'?min_price=1000&max_price=9999')->assertSee('Item Beta')
                ->assertDontSee('Item Zulu')->assertDontSee('Item Alpha')->assertDontSee('class="nb-cart-form"', false);
            $this->get($url.'?stock=1&brand=Test&min_price=950&max_price=950')
                ->assertSee('Item Zulu')->assertDontSee('Item Beta')->assertDontSee('Item Alpha')
                ->assertSee('class="nb-cart-form"', false)->assertSee('Сбросить');
            $this->get($url.'?brand=Other&stock=1')->assertDontSee('Item Beta')->assertSee('Измените фильтры');
        }
    }

    public function test_search_and_safe_ordering(): void
    {
        foreach (['Test', 'UX-Zulu', 'Zulu'] as $term) {
            $this->get('/catalog?q='.$term.'&sort=invalid')->assertOk()->assertSee('Item Zulu')->assertDontSee('Item Beta');
        }
        $this->get('/catalog?sort[]=name&brand[]=Test')->assertOk();
    }
}
