<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class VividTest extends TestCase
{
    use RefreshDatabase;

    private $path = '/api/suppliers/vivid';

    protected function setUp(): void
    {
        parent::setUp();
        $secret = Str::random(64);
        config(['suppliers.vivid.mode' => 'catalog', 'suppliers.vivid.hash' => hash('sha256', $secret)]);
        $this->withToken($secret);
    }

    private function body(array $rows, int $rev = 1): array
    {
        return ['operation' => (string) Str::uuid(), 'revision' => $rev, 'rows' => $rows];
    }

    private function row(): array
    {
        return ['id' => '1234567', 'price' => 705, 'quantity' => 5, 'name' => 'Очиститель', 'brand' => 'Example', 'article' => 'MT00',
            'category' => 'Автохимия', 'kind' => 'Очистители', 'description' => 'Описание', 'attributes' => ['Размер' => 'XL'], 'media' => []];
    }

    public function test_public_catalog_sitemap_repair_and_automatic_discovery(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->postJson($this->path, $this->body([$this->row()]))->assertOk();
        $slug = DB::table('products')->value('url_slug');
        $category = DB::table('manual_categories')->value('slug');
        $this->assertDatabaseHas('supplier_products', ['indexable' => true]);
        $this->assertSame(3, DB::table('supplier_categories')->where('indexable', true)->count());
        DB::table('supplier_products')->update(['indexable' => false]);
        DB::table('supplier_categories')->update(['indexable' => false]);
        $this->get('/sitemap-manual-categories.xml')->assertOk()->assertDontSee($category);
        $this->artisan('vivid:index 2 3 --apply')->assertFailed();
        $this->artisan('vivid:index 1 3')->assertSuccessful();
        $this->assertDatabaseHas('supplier_products', ['indexable' => false]);
        $this->artisan('vivid:index 1 3 --apply')->assertSuccessful();
        $this->artisan('vivid:index 1 3 --apply')->expectsOutputToContain('товаров 0')->assertSuccessful();
        $this->get('/sitemap-products-1.xml')->assertOk()->assertSee('/product/'.$slug);
        $this->get('/sitemap-manual-categories.xml')->assertOk()->assertSee('/category/'.$category);
        $pipeline = app(\App\Services\Seo\PrimarySeoPipelineService::class);
        $this->assertEquals(1, $pipeline->runDiscovery(true)->dispatched);
        $this->assertEquals(3, $pipeline->runManualCategoryDiscovery(true)->dispatched);
    }

    public function test_disabled_and_isolated(): void
    {
        $b = $this->body([$this->row()]);
        config(['suppliers.vivid.mode' => 'off']);
        $this->postJson($this->path, $b)->assertNotFound();
        config(['suppliers.vivid.mode' => 'offers']);
        $this->postJson($this->path, $b)->assertNotFound();
        $this->withToken(Str::random(55))->patchJson($this->path, $b)->assertForbidden();
    }

    public function test_stock_only_and_atomic_guards(): void
    {
        $rows = [];
        foreach (range(1, 4) as $id) {
            $rows[] = array_replace($this->row(), ['id' => (string) $id]);
        }
        $body = $this->body($rows);
        $this->postJson($this->path, $body)->assertOk();
        $this->postJson($this->path, $body)->assertOk();
        $this->assertDatabaseCount('products', 4);
        $this->assertDatabaseCount('manual_categories', 3);
        $this->assertDatabaseCount('supplier_operations', 1);
        $body['rows'][0]['quantity'] = 0;
        $this->postJson($this->path, $body)->assertStatus(409);
        $offers = array_map(fn ($r) => array_intersect_key($r, array_flip(['id', 'price', 'quantity'])), $rows);
        $offers[0]['price'] = 708;
        $offers[0]['quantity'] = $offers[1]['quantity'] = 0;
        $this->patchJson($this->path, $this->body($offers, 2))->assertStatus(409);
        $this->assertDatabaseMissing('products', ['price_kzt' => '708']);
        $this->patchJson($this->path, $this->body(array_slice($offers, 1), 2))->assertStatus(409);
        $offers[1]['quantity'] = 3;
        config(['suppliers.vivid.mode' => 'offers']);
        $this->patchJson($this->path, $this->body($offers, 2))->assertOk();
        $this->assertDatabaseHas('products', ['quantity' => 0, 'price_kzt' => '708', 'source_description' => 'Описание', 'available' => 0]);
        $this->patchJson($this->path, $this->body($offers, 1))->assertStatus(409);
        $this->assertDatabaseCount('supplier_products', 4);
    }

    public function test_rejects_private_fields_and_invalid_prices(): void
    {
        foreach ([['cost' => 1], ['price' => 0], ['quantity' => null], ['description' => 'vivid.kz'], ['attributes' => ['cost' => '1']]] as $bad) {
            $this->postJson($this->path, $this->body([array_replace($this->row(), $bad)]))->assertStatus(422);
        }
        $this->assertDatabaseCount('products', 0);
    }

    public function test_content_and_image(): void
    {
        $encoded = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
        $data = base64_decode($encoded);
        $hash = hash('sha256', $data);
        $row = $this->row();
        $row['media'][] = ['filename' => substr($hash, 0, 24).'.png', 'encoded' => $encoded, 'sha256' => $hash, 'bytes' => strlen($data)];
        $body = $this->body([$row]);
        $this->postJson($this->path, $body)->assertForbidden();
        config(['suppliers.vivid.images' => true]);
        $this->postJson($this->path, $body)->assertOk();
        $this->postJson($this->path, $this->body([$row], 2))->assertOk();
        $this->assertDatabaseCount('supplier_media', 1);
        $this->assertDatabaseCount('supplier_product_media', 1);
        $this->get('/supplier-images/'.$hash)->assertOk();
        $root = DB::table('manual_categories')->whereNull('parent_id')->value('slug');
        $this->get('/category/'.$root)->assertOk()->assertSee('Очиститель')->assertSee('В наличии')->assertDontSee('Поставка 1–2 дня');
        $slug = DB::table('products')->value('url_slug');
        $this->assertStringNotContainsString('1234567', $slug);
        $this->get('/product/'.$slug)->assertOk()->assertSee('MT00')->assertDontSee('vivid', false)->assertDontSee('1234567')->assertDontSee('1–2 дня');
    }

    public function test_same_external_id_isolated_from_io(): void
    {
        $row = $this->row();
        $this->postJson($this->path, $this->body([$row]))->assertOk();
        $product = (array) DB::table('products')->first();
        $mapping = (array) DB::table('supplier_products')->first();
        unset($product['id']);
        $product['source'] = $mapping['supplier_code'] = 'io';
        $product['sku'] = $product['source_offer_id'] = $mapping['sku'] = 'IO-1234567';
        $product['url_slug'] = 'existing-io';
        DB::table('products')->insert($product);
        DB::table('supplier_products')->insert($mapping);
        $this->patchJson($this->path, $this->body([['id' => '1234567', 'price' => 999, 'quantity' => 11]], 2))->assertOk();
        $this->assertDatabaseHas('products', ['source' => 'io', 'quantity' => 5, 'price_kzt' => '705']);
        $this->assertDatabaseHas('products', ['source' => 'vivid', 'quantity' => 11, 'price_kzt' => '999']);
        $this->assertDatabaseCount('kaspi_work_queue', 0);
    }

    public function test_local_snapshot_twice(): void
    {
        $path = getenv('VIVID_FIXTURE');
        if (! $path) {
            $this->markTestSkipped('Optional private local snapshot');
        }
        $rows = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        foreach ([1, 2] as $revision) {
            foreach (array_chunk($rows, 25) as $chunk) {
                $this->postJson($this->path, $this->body($chunk, $revision))->assertOk()->assertJsonPath('count', count($chunk));
            }
            $this->assertDatabaseCount('products', count($rows));
            $this->assertDatabaseCount('supplier_products', count($rows));
        }
        $offers = array_map(fn ($r) => array_intersect_key($r, array_flip(['id', 'price', 'quantity'])), $rows);
        $this->patchJson($this->path, $this->body($offers, 3))->assertOk();
        fwrite(STDERR, 'Snapshot '.count($rows).' nodes '.DB::table('supplier_categories')->count().PHP_EOL);
    }
}
