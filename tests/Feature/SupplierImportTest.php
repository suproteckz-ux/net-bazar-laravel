<?php

namespace Tests\Feature;

use App\Services\SupplierParts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupplierImportTest extends TestCase
{
    use RefreshDatabase;

    private string $api = '/api/suppliers/io/';

    private array $cats;

    private array $items;

    protected function setUp(): void
    {
        parent::setUp();
        $token = Str::random(48);
        config(['suppliers.io.mode' => 'pilot', 'suppliers.io.token' => $token, 'kaspi.api_token' => Str::random(40), 'netbazar.catalog_baseline_offers' => 1]);
        $this->withToken($token);
        $path = getenv('IO_FIXTURE');
        if ($path) {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path));
            $this->cats = json_decode($zip->getFromName('categories.plan.json'), true)['categories'];
            $this->items = json_decode($zip->getFromName('supplier.plan.json'), true)['entries'];
            foreach ($this->items as &$item) {
                foreach ($item['media'] as &$m) {
                    $m['encoded'] = base64_encode($zip->getFromName('media/'.$m['filename']));
                }
            }
            $zip->close();

            return;
        }
        $this->cats = [];
        foreach (array_merge(['1697', '77472'], range(20000, 20125)) as $i => $id) {
            $this->cats[] = ['external_id' => (string) $id, 'key' => 'io:category:'.$id, 'parent_key' => $i ? 'io:category:1697' : null, 'name' => $i ? 'Антигели' : 'АВТОХИМИЯ', 'source_name' => 'Тест', 'slug' => 'io-avtohimiya-'.$id, 'kaspi_parent_id' => null];
        }
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $sha = hash('sha256', $bytes);
        foreach (config('suppliers.io.pilot_products') as $i => $id) {
            $q = $i < 3 ? 1 : 0;
            $this->items[] = ['key' => 'io:product:'.$id, 'external_id' => $id, 'sku' => 'IO-'.$id, 'observed_at' => '2026-12-19 18:02:23+05:00', 'offer' => ['price_kzt' => 1000, 'quantity' => $q, 'available' => $q, 'stock_state' => $q ? 'in_stock' : 'out_of_stock', 'delivery_days' => $q ? [1, 2] : null], 'content' => ['name' => 'Антигель '.$id, 'brand' => 'Brand', 'article' => 'Ln2107', 'description' => 'Описание товара', 'category_keys' => ['io:category:1697', 'io:category:77472'], 'attributes' => ['Применение' => 'Тест']], 'media' => [['sha256' => $sha, 'filename' => substr($sha, 0, 24).'.png', 'bytes' => strlen($bytes), 'encoded' => base64_encode($bytes)]]];
        }
    }

    private function body(int $rev = 1): array
    {
        return ['supplier' => 'io', 'operation_id' => (string) Str::uuid(), 'revision' => $rev];
    }

    private function pilot(): array
    {
        return array_values(array_filter($this->cats, fn ($cat) => in_array($cat['external_id'], config('suppliers.io.pilot_categories'))));
    }

    public function test_tree(): void
    {
        config(['suppliers.io.mode' => 'full']);
        $this->putJson($this->api.'categories', $this->body() + ['categories' => $this->cats])->assertOk();
        $ids = DB::table('supplier_categories')->pluck('manual_category_id', 'external_category_id');
        $this->assertCount(128, $ids);
        $this->cats[1]['name'] = 'Новое имя';
        $this->cats[] = array_replace($this->cats[1], ['external_id' => '990099', 'key' => 'io:category:990099', 'slug' => 'io-avtohimiya-990099']);
        $this->putJson($this->api.'categories', $this->body(2) + ['categories' => $this->cats])->assertOk();
        $this->assertDatabaseCount('supplier_categories', 129);
        $this->assertDatabaseHas('manual_categories', ['id' => $ids[$this->cats[1]['external_id']], 'name' => 'Новое имя', 'is_active' => 0]);
        $this->items[0]['content']['category_keys'][] = $this->cats[128]['key'];
        $this->putJson($this->api.'products', $this->body() + ['entries' => $this->items])->assertOk();
        $this->assertSame(3, DB::table('manual_categories')->where('is_active', 1)->count());
        $this->get('/category/io-avtohimiya-1697')->assertOk()->assertViewHas('products', fn ($p) => $p->total() === 5);
    }

    public function test_guards(): void
    {
        $body = $this->body() + ['categories' => $this->pilot(), 'entries' => $this->items];
        $this->postJson($this->api.'validate', $body)->assertOk();
        $this->assertDatabaseCount('manual_categories', 0);
        $this->assertDatabaseCount('supplier_operations', 0);
        $this->assertDatabaseCount('supplier_media', 0);
        $this->putJson($this->api.'categories', $this->body() + ['categories' => $this->cats])->assertForbidden();
        $this->assertDatabaseCount('supplier_categories', 0);
        $body['entries'][4]['offer']['markup'] = 123;
        $this->postJson($this->api.'validate', $body)->assertStatus(422);
        config(['suppliers.io.mode' => 'validate']);
        $this->putJson($this->api.'categories', [])->assertForbidden();
        $this->withToken('invalid')->getJson($this->api.'state')->assertForbidden();
        config(['suppliers.io.mode' => 'off']);
        $this->getJson($this->api.'state')->assertNotFound();
    }

    public function test_identity_and_public_index(): void
    {
        config(['suppliers.io.mode' => 'full']);
        $this->putJson($this->api.'categories', $this->body() + ['categories' => $this->pilot()])->assertOk();
        $one = $this->items[0];
        $two = $this->items[1];
        $two['content']['brand'] = 'Different';
        $two['content']['article'] = $one['content']['article'].'-';
        $two['content']['description'] = null;
        $two['media'] = [];
        $this->putJson($this->api.'products', $this->body() + ['entries' => [$one, $two]])->assertOk();
        $this->assertDatabaseCount('supplier_products', 2);
        $this->get('/sitemap-products-1.xml')->assertOk()->assertSee('io-'.$one['external_id']);
        $this->get('/sitemap-manual-categories.xml')->assertOk()->assertSee('io-avtohimiya-1697');
        DB::table('supplier_product_media')->where('sku', $two['sku'])->delete();
        DB::table('supplier_products')->where('sku', $two['sku'])->delete();
        DB::table('products')->where('sku', $two['sku'])->update(['source' => 'manual', 'price_kzt' => '55']);
        $this->putJson($this->api.'products', $this->body(2) + ['entries' => [$two]])->assertStatus(409);
        $this->assertDatabaseHas('products', ['sku' => $two['sku'], 'source' => 'manual', 'price_kzt' => '55']);
    }

    public function test_cycle(): void
    {
        $this->putJson($this->api.'categories', $this->body() + ['categories' => $this->pilot()])->assertOk();
        $body = $this->body() + ['entries' => $this->items];
        $bad = $body;
        $bad['entries'][4]['media'][0]['encoded'] = 'bad';
        $this->putJson($this->api.'products', $bad)->assertStatus(422);
        $this->assertDatabaseCount('supplier_products', 0);
        $this->assertDatabaseCount('supplier_media', 0);
        $response = $this->putJson($this->api.'products', $body)->assertOk()->json();
        $this->putJson($this->api.'products', $body)->assertExactJson($response);
        $this->getJson($this->api.'state?operation_id='.$body['operation_id'])->assertExactJson($response);
        $body['revision'] = 2;
        $this->putJson($this->api.'products', $body)->assertStatus(409);
        $this->putJson($this->api.'products', $this->body(2) + ['entries' => $this->items])->assertOk();
        $this->assertDatabaseCount('supplier_products', 5);
        $this->assertDatabaseCount('product_manual_categories', 10);
        $this->assertDatabaseCount('kaspi_work_queue', 0);
        $this->get('/')->assertOk()->assertSee('АВТОХИМИЯ');
        $this->get('/category/io-avtohimiya-77472')->assertOk()->assertSee('noindex')->assertSee('Поставка 1–2 дня')->assertSee('Нет в наличии');
        $this->get('/catalog?q=Ln-2107')->assertOk()->assertSee($this->items[0]['content']['name']);
        $this->get('/sitemap-manual-categories.xml')->assertOk()->assertDontSee('io-avtohimiya');
        foreach ($this->items as $i => $item) {
            $p = DB::table('products')->where('sku', $item['sku'])->first();
            $this->assertSame($item['offer']['price_kzt'], (int) $p->price_kzt);
            $this->assertSame($item['offer']['quantity'], (int) $p->quantity);
            $page = $this->get('/product/'.$p->url_slug)->assertOk()->assertSee('noindex')->assertSee('canonical')->assertSee('Product')->assertSee('Offer')->assertSee($i < 3 ? 'В наличии · Поставка 1–2 дня' : 'Нет в наличии')->assertSee($i < 3 ? 'InStock' : 'OutOfStock')->assertSee($item['content']['article'])->assertSee(mb_substr($item['content']['description'], 0, 20))->assertDontSee('markup')->assertDontSee('purchase_price');
            $hash = $item['media'][0]['sha256'];
            $page->assertSee('/supplier-images/'.$hash);
            $image = $this->get('/supplier-images/'.$hash)->assertOk()->getContent();
            $this->assertSame($hash, hash('sha256', $image));
            if ($dir = getenv('IO_SCREENSHOTS')) {
                file_put_contents($dir.'/'.$p->sku.'.html', $page->getContent());
                file_put_contents($dir.'/'.$hash, $image);
            }
        }
        $this->postJson('/cart/items', ['sku' => $this->items[0]['sku']])->assertOk();
        $this->postJson('/cart/items', ['sku' => $this->items[4]['sku']])->assertStatus(409);
        $first = $this->items[0];
        $sku = $first['sku'];
        DB::table('products')->where('sku', $sku)->update(['editorial_description' => 'Редакция']);
        unset($first['content'],$first['media']);
        $first['offer'] = $this->items[4]['offer'];
        $first['offer']['price_kzt'] = 9876;
        $this->patchJson($this->api.'offers', $this->body(3) + ['entries' => [$first]])->assertOk();
        $this->patchJson($this->api.'offers', $this->body(2) + ['entries' => [$first]])->assertStatus(409);
        $xml = '<kaspiShopping:kaspi_catalog xmlns:kaspiShopping="kaspiShopping"><kaspiShopping:merchantid>Avtoximiya</kaspiShopping:merchantid><kaspiShopping:offers>';
        foreach (['NORMAL', $sku] as $key) {
            $xml .= '<kaspiShopping:offer sku="'.$key.'"><kaspiShopping:model>Normal</kaspiShopping:model><kaspiShopping:brand>Test</kaspiShopping:brand><kaspiShopping:price>1234.00</kaspiShopping:price><kaspiShopping:availabilities><kaspiShopping:availability storeId="PP3" stockCount="7" preOrder="0" available="yes"/></kaspiShopping:availabilities></kaspiShopping:offer>';
        }
        $file = tempnam(sys_get_temp_dir(), 'io');
        try {
            file_put_contents($file, $xml.'</kaspiShopping:offers></kaspiShopping:kaspi_catalog>');
            $this->artisan('netbazar:catalog-import', ['--file' => $file])->assertSuccessful();
        } finally {
            unlink($file);
        }
        $this->assertDatabaseHas('products', ['sku' => 'NORMAL', 'quantity' => 7]);
        $this->assertDatabaseHas('products', ['sku' => $sku, 'source' => 'io', 'price_kzt' => '9876', 'quantity' => 0, 'editorial_description' => 'Редакция']);
        $this->assertDatabaseHas('stock_pp3', ['sku' => $sku, 'quantity' => 0, 'state' => 'out_of_stock']);
        foreach (array_slice($this->items, 1) as $row) {
            $this->assertDatabaseHas('stock_pp3', ['sku' => $row['sku'], 'quantity' => $row['offer']['quantity']]);
        }
        DB::table('products')->where('sku', 'NORMAL')->update(['url_slug' => 'normal-test']);
        $this->get('/sitemap-products-1.xml')->assertOk()->assertSee('normal-test')->assertDontSee('-io-');
        $this->withToken(config('kaspi.api_token'));
        $this->postJson('/api/catalog/products', ['products' => [], 'deletions' => [$sku]])->assertStatus(409);
        foreach (['candidates', 'widget-candidates'] as $method) {
            $this->getJson('/api/kaspi/'.$method)->assertOk()->assertDontSee('IO-');
        }
        $this->assertFalse(DB::table('kaspi_work_queue')->where('sku', 'like', 'IO-%')->exists());
    }

    public function test_temporary_pilot_is_scoped_and_revocable(): void
    {
        config(['suppliers.io.mode' => 'off', 'suppliers.io.token' => '']);
        $previous = storage_path();
        $this->app->useStoragePath($previous.'/framework/testing/io-'.Str::uuid());
        try {
            $token = bin2hex(random_bytes(32));
            $this->artisan('io:pilot', ['mode' => 'full'])->assertFailed();
            $this->artisan('io:pilot', ['mode' => 'validate', 'verifier' => hash('sha256', $token)])->assertSuccessful();
            $this->getJson($this->api.'state')->assertForbidden();
            $this->withToken($token)->getJson($this->api.'state')->assertOk();
            $this->putJson($this->api.'categories', $this->body() + ['categories' => $this->pilot()])->assertForbidden();
            $this->artisan('io:pilot', ['mode' => 'pilot'])->assertSuccessful();
            $this->putJson($this->api.'categories', $this->body() + ['categories' => $this->cats])->assertForbidden();
            $this->putJson($this->api.'categories', $this->body() + ['categories' => $this->pilot()])->assertOk();
            $this->assertSame('off', config('suppliers.io.mode'));
            $this->artisan('io:pilot', ['mode' => 'off'])->assertSuccessful();
            $this->getJson($this->api.'state')->assertNotFound();
        } finally {
            $this->app->useStoragePath($previous);
        }
    }

    public function test_bulk_upload_parts_audit_and_index(): void
    {
        config(['suppliers.io.mode' => 'off', 'suppliers.io.token' => '']);
        $previous = storage_path();
        $this->app->useStoragePath($previous.'/framework/testing/io-'.Str::uuid());
        try {
            $token = bin2hex(random_bytes(32));
            $this->artisan('io:pilot', ['mode' => 'validate', 'verifier' => hash('sha256', $token)])->assertSuccessful();
            $this->artisan('io:pilot', ['mode' => 'bulk'])->assertSuccessful();
            $this->withToken($token);
            $this->putJson($this->api.'categories', $this->body() + ['categories' => $this->cats])->assertOk();
            $part = $this->items[0]['media'][0];
            $bytes = base64_decode($part['encoded']);
            $hash = hash('sha256', $bytes);
            $this->call('PUT', $this->api.'parts/'.$hash, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token], 'wrong')->assertStatus(422);
            $this->call('PUT', $this->api.'parts/'.$hash, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token], $bytes)->assertOk();
            $this->items[0]['media'][0]['encoded'] = [$hash];
            $this->putJson($this->api.'products', $this->body() + ['entries' => $this->items])->assertOk();
            $this->items[0]['media'][0]['encoded'] = '@stored';
            $this->putJson($this->api.'products', $this->body(2) + ['entries' => $this->items])->assertOk();
            $this->getJson($this->api.'state?audit=1')->assertOk()->assertJsonCount(5, 'products')->assertJsonCount(128, 'categories')->assertJsonPath('queue', 0);
            $this->assertDatabaseHas('supplier_products', ['sku' => $this->items[0]['sku'], 'indexable' => 0]);
            $this->artisan('io:index', ['products' => 6, 'categories' => 2])->assertFailed();
            $this->artisan('io:index', ['products' => 5, 'categories' => 2])->assertSuccessful();
            $this->assertDatabaseHas('supplier_products', ['sku' => $this->items[0]['sku'], 'indexable' => 1]);
            $this->artisan('io:pilot', ['mode' => 'off'])->assertSuccessful();
            $this->assertFileDoesNotExist(SupplierParts::directory().'/'.$hash);
        } finally {
            $this->app->useStoragePath($previous);
        }
    }

    public function test_daily_offers_are_atomic_scoped_and_idempotent(): void
    {
        $this->putJson($this->api.'categories', $this->body() + ['categories' => $this->pilot()])->assertOk();
        foreach ($this->items as &$item) {
            $item['observed_at'] = date('Y-m-d H:i:sP', time() - 60);
        }
        unset($item);
        $this->putJson($this->api.'products', $this->body() + ['entries' => $this->items])->assertOk();
        $url = $this->api.'daily';
        config(['suppliers.io.mode' => 'off', 'suppliers.io.offers_hash' => '']);
        $this->getJson($url)->assertNotFound();
        $secret = Str::random(64);
        config(['suppliers.io.offers_hash' => hash('sha256', $secret)]);
        $this->getJson($url)->assertForbidden();
        $this->withToken($secret)->getJson($url)->assertOk()->assertJsonCount(5, 'ids');
        $this->putJson($this->api.'products', [])->assertStatus(404);
        $before = DB::table('products')->orderBy('sku')->get();
        $body = ['operation_id' => (string) Str::uuid(), 'observed_at' => date('Y-m-d H:i:sP'), 'entries' => array_map(fn ($item) => ['external_id' => $item['external_id'], 'quantity' => $item['offer']['quantity'], 'price_kzt' => 1000], $this->items)];
        $body['entries'][0]['quantity'] = 3;
        $body['entries'][1]['price_kzt'] = 1050;
        $bad = $body;
        array_pop($bad['entries']);
        $this->patchJson($url, $bad)->assertConflict();
        $bad = $body;
        $bad['entries'][4] = $bad['entries'][0];
        $this->patchJson($url, $bad)->assertConflict();
        $bad = $body;
        $bad['entries'][3]['name'] = 'forbidden';
        $this->patchJson($url, $bad)->assertUnprocessable();
        $bad = $body;
        $bad['entries'][1]['quantity'] = 0;
        $this->patchJson($url, $bad)->assertUnprocessable();
        $this->assertEquals($before, DB::table('products')->orderBy('sku')->get());
        $receipt = $this->patchJson($url, $body)->assertOk()->assertJson(['received' => 5, 'prices' => 1, 'stocks' => 1, 'skipped' => 3])->json();
        $this->patchJson($url, $body)->assertExactJson($receipt);
        $this->patchJson($url, $bad)->assertConflict();
        $this->assertDatabaseHas('stock_pp3', ['sku' => $this->items[0]['sku'], 'quantity' => 3]);
        $this->assertDatabaseHas('products', ['sku' => $this->items[1]['sku'], 'price_kzt' => 1050]);
        $clean = fn ($p) => array_diff_key((array) $p, array_flip(['quantity', 'price_kzt', 'last_imported_at']));
        $this->assertEquals($before->map($clean), DB::table('products')->orderBy('sku')->get()->map($clean));
    }
}
