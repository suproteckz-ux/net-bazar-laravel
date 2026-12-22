<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChairsTest extends TestCase
{
    use RefreshDatabase;

    private string $path   = '/api/suppliers/chairs';
    private string $secret = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = Str::random(64);
        config(['suppliers.chairs.mode' => 'catalog', 'suppliers.chairs.hash' => hash('sha256', $this->secret)]);
        $this->withToken($this->secret);
    }

    private function body(array $rows, int $rev = 1): array
    {
        return ['operation' => (string) Str::uuid(), 'revision' => $rev, 'rows' => $rows];
    }

    private function row(array $override = []): array
    {
        return array_replace([
            'article' => '5012A', 'price' => 85000, 'quantity' => 10,
            'name' => 'Офисное кресло Метро', 'brand' => 'Арт Строй Мебель',
            'description' => 'Удобное кресло для офиса',
            'attributes' => ['Цвет' => 'Чёрный', 'Максимальная нагрузка' => '120 кг'],
            'category' => 'С подголовником', 'media' => [],
        ], $override);
    }

    public function test_full_import_creates_product_and_categories(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->postJson($this->path, $this->body([$this->row()]))->assertOk();

        $this->assertDatabaseHas('products', ['source' => 'chairs', 'sku' => 'CH-5012a']);
        $this->assertDatabaseHas('supplier_products', ['supplier_code' => 'chairs', 'normalized_article' => '5012a']);
        $root = DB::table('manual_categories')->whereNull('parent_id')->value('slug');
        $this->assertSame('chairs-ofisnye-kresla', $root);
        $this->assertDatabaseCount('manual_categories', 2);
        $this->assertDatabaseCount('supplier_categories', 2);
    }

    public function test_disabled_and_isolated(): void
    {
        $b = $this->body([$this->row()]);
        config(['suppliers.chairs.mode' => 'off']);
        $this->postJson($this->path, $b)->assertNotFound();
        config(['suppliers.chairs.mode' => 'offers']);
        $this->postJson($this->path, $b)->assertNotFound();
        $this->withToken(Str::random(55))->patchJson($this->path, $b)->assertForbidden();
    }

    public function test_daily_patch_updates_stock(): void
    {
        $rows = array_map(fn ($i) => $this->row(['article' => "ART{$i}"]), range(1, 4));
        $this->postJson($this->path, $this->body($rows))->assertOk();
        $this->assertDatabaseHas('products', ['quantity' => 10, 'available' => 1]);

        config(['suppliers.chairs.mode' => 'offers']);
        // 1 of 4 goes to 0 — 25 % < 30 % threshold, should pass
        $daily = [
            ['article' => 'ART1', 'price' => 90000, 'quantity' => 0],
            ['article' => 'ART2', 'price' => 85000, 'quantity' => 10],
            ['article' => 'ART3', 'price' => 85000, 'quantity' => 10],
            ['article' => 'ART4', 'price' => 85000, 'quantity' => 10],
        ];
        $this->patchJson($this->path, $this->body($daily, 2))->assertOk();
        $this->assertDatabaseHas('products', ['source' => 'chairs', 'sku' => 'CH-art1', 'quantity' => 0, 'price_kzt' => '90000', 'available' => 0]);
    }

    public function test_anomaly_guard_blocks_mass_stock_wipeout(): void
    {
        $rows = [];
        foreach (range(1, 4) as $i) {
            $rows[] = $this->row(['article' => "ART{$i}"]);
        }
        $this->postJson($this->path, $this->body($rows))->assertOk();
        $this->assertDatabaseCount('products', 4);

        // wipe > 30% of in-stock → 409
        $body = $this->body($rows);
        $body['rows'][0]['quantity'] = 0;
        $this->postJson($this->path, $body)->assertStatus(409);
    }

    public function test_rejects_invalid_attributes_and_blocked_text(): void
    {
        $bad_attr = $this->row(['attributes' => ['закупочная_цена' => '100']]);
        $this->postJson($this->path, $this->body([$bad_attr]))->assertStatus(422);

        $url_in_desc = $this->row(['description' => 'Купить на https://example.com']);
        $this->postJson($this->path, $this->body([$url_in_desc]))->assertStatus(422);
    }

    public function test_category_page_shows_chairs_status(): void
    {
        $encoded = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
        $data    = base64_decode($encoded);
        $hash    = hash('sha256', $data);
        $row     = $this->row();
        $row['media'][] = ['filename' => substr($hash, 0, 24).'.png', 'encoded' => $encoded,
                           'sha256' => $hash, 'bytes' => strlen($data)];
        $this->postJson($this->path, $this->body([$row]))->assertOk();

        // Imported products are staged (present=0) — not visible in catalog until published
        $catSlug = DB::table('manual_categories')->whereNull('parent_id')->value('slug');
        $this->get('/category/'.$catSlug)->assertOk()->assertDontSee('Офисное кресло Метро');
        $this->assertDatabaseHas('products', ['source' => 'chairs', 'present' => 0]);

        // After chairs:publish they become visible with the correct status label
        $this->artisan('chairs:publish')->assertSuccessful();
        $this->assertDatabaseHas('products', ['source' => 'chairs', 'present' => 1]);

        $this->get('/category/'.$catSlug)
            ->assertOk()
            ->assertSee('Офисное кресло Метро')
            ->assertSee('В наличии')
            ->assertDontSee('Поставка 1–2 дня');

        $slug = DB::table('products')->value('url_slug');
        $this->get('/product/'.$slug)
            ->assertOk()
            ->assertSee('5012A')
            ->assertDontSee('Поставка 1–2 дня');
    }

    public function test_idempotent_operation(): void
    {
        $body = $this->body([$this->row()]);
        $this->postJson($this->path, $body)->assertOk();
        $this->postJson($this->path, $body)->assertOk();
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('supplier_operations', 1);
    }

    public function test_no_cross_contamination_with_vivid(): void
    {
        $secret = Str::random(64);
        config(['suppliers.vivid.mode' => 'catalog', 'suppliers.vivid.hash' => hash('sha256', $secret),
                'suppliers.vivid.images' => false]);

        // Same normalized article as chairs row
        $vividRow = ['id' => '999', 'price' => 85000, 'quantity' => 5, 'name' => 'Очиститель Комфорт',
                     'brand' => 'B', 'article' => '5012A', 'category' => 'Авто', 'kind' => 'Масла',
                     'description' => '', 'attributes' => [], 'media' => []];
        $this->withToken($secret)->postJson('/api/suppliers/vivid',
            ['operation' => (string) Str::uuid(), 'revision' => 1, 'rows' => [$vividRow]])->assertOk();

        // chairs with same article gets its own SKU CH-5012a (Vivid has NB-{hash})
        // Restore chairs token after switching to Vivid token above
        $this->withToken($this->secret)->postJson($this->path, $this->body([$this->row()]))->assertOk();
        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseHas('products', ['source' => 'chairs', 'sku' => 'CH-5012a']);
        $this->assertDatabaseHas('products', ['source' => 'vivid']);
    }
}
