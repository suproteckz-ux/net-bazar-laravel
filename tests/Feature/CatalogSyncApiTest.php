<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CatalogSyncApiTest extends TestCase
{
    use RefreshDatabase;

    private string $token = 'test-token-that-is-at-least-32-characters-long';

    private const JPEG_FILENAME = 'abcdef1234567890abcdef12.jpg';
    private const PNG_FILENAME  = 'fedcba9876543210fedcba98.png';

    protected function setUp(): void
    {
        parent::setUp();
        config(['kaspi.api_token' => $this->token]);
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer ' . $this->token];
    }

    // ─── Auth ────────────────────────────────────────────────────────────────

    public function test_catalog_products_requires_auth(): void
    {
        $this->postJson('/api/catalog/products', ['products' => [], 'deletions' => ['SKU-1']])
            ->assertStatus(403);
    }

    public function test_media_upload_requires_auth(): void
    {
        $this->call('POST', '/api/media/images?filename=' . self::JPEG_FILENAME,
            [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $this->makeJpeg())
            ->assertStatus(403);
    }

    // ─── POST /api/catalog/products ──────────────────────────────────────────

    public function test_new_product_created_with_work_queue_entry(): void
    {
        $resp = $this->withHeaders($this->auth())
            ->postJson('/api/catalog/products', [
                'products' => [
                    ['sku' => 'NEW-001', 'name' => 'Test', 'brand' => 'Brand', 'price_kzt' => 1000.0, 'quantity' => 5, 'available' => true],
                ],
            ])
            ->assertOk()
            ->assertJson(['upserted' => 1, 'deleted' => 0]);

        $this->assertDatabaseHas('products', ['sku' => 'NEW-001', 'present' => 1, 'source' => 'feed']);
        $this->assertDatabaseHas('stock_pp3', ['sku' => 'NEW-001', 'quantity' => 5]);
        $this->assertDatabaseHas('kaspi_work_queue', ['sku' => 'NEW-001', 'widget_pending' => 1, 'parser_pending' => 1]);
    }

    public function test_existing_product_updated_no_new_queue_entry(): void
    {
        $this->seedProduct('EXIST-001');

        $this->withHeaders($this->auth())
            ->postJson('/api/catalog/products', [
                'products' => [
                    ['sku' => 'EXIST-001', 'name' => 'Updated Name', 'brand' => 'Brand', 'price_kzt' => 2000.0, 'quantity' => 3, 'available' => true],
                ],
            ])
            ->assertOk()
            ->assertJson(['upserted' => 1, 'deleted' => 0]);

        $this->assertDatabaseHas('products', ['sku' => 'EXIST-001', 'name' => 'Updated Name', 'price_kzt' => '2000']);
        $this->assertDatabaseMissing('kaspi_work_queue', ['sku' => 'EXIST-001']);
    }

    public function test_new_product_source_is_feed(): void
    {
        $this->withHeaders($this->auth())
            ->postJson('/api/catalog/products', [
                'products' => [
                    ['sku' => 'SRC-NEW', 'name' => 'Test', 'brand' => 'B', 'price_kzt' => 100.0, 'quantity' => 1, 'available' => true],
                ],
            ])
            ->assertOk();

        // New product created via catalog API must be source='feed' so the hourly
        // catalog-import job can manage it (Phase 1 reset + Phase 3 zeroing).
        $this->assertDatabaseHas('products', ['sku' => 'SRC-NEW', 'source' => 'feed']);
    }

    public function test_manual_product_source_not_overwritten_by_api(): void
    {
        // Seed a manually-created product.
        $this->seedProduct('SRC-MANUAL');
        DB::table('products')->where('sku', 'SRC-MANUAL')->update(['source' => 'manual']);

        // Push via catalog API should update price/stock but NOT touch source.
        $this->withHeaders($this->auth())
            ->postJson('/api/catalog/products', [
                'products' => [
                    ['sku' => 'SRC-MANUAL', 'name' => 'Updated', 'brand' => 'B', 'price_kzt' => 999.0, 'quantity' => 2, 'available' => true],
                ],
            ])
            ->assertOk();

        $p = DB::table('products')->where('sku', 'SRC-MANUAL')->first();
        $this->assertEquals('manual', $p->source, 'source=manual must survive API update');
        $this->assertEquals('999', $p->price_kzt, 'price must be updated');
    }

    public function test_editorial_fields_preserved_on_update(): void
    {
        $this->seedProduct('EDIT-001');
        DB::table('products')->where('sku', 'EDIT-001')->update([
            'editorial_description' => 'Hand-written description',
            'editorial_photos_json' => '["https://example.com/photo.jpg"]',
        ]);

        $this->withHeaders($this->auth())
            ->postJson('/api/catalog/products', [
                'products' => [
                    ['sku' => 'EDIT-001', 'name' => 'New Name', 'brand' => 'B', 'price_kzt' => 500.0, 'quantity' => 1, 'available' => true],
                ],
            ])
            ->assertOk();

        $row = DB::table('products')->where('sku', 'EDIT-001')->first();
        $this->assertSame('Hand-written description', $row->editorial_description);
        $this->assertSame('["https://example.com/photo.jpg"]', $row->editorial_photos_json);
    }

    public function test_soft_delete_via_deletions(): void
    {
        $this->seedProduct('DEL-001');

        $this->withHeaders($this->auth())
            ->postJson('/api/catalog/products', [
                'products'  => [],
                'deletions' => ['DEL-001'],
            ])
            ->assertOk()
            ->assertJson(['upserted' => 0, 'deleted' => 1]);

        $this->assertDatabaseHas('products', ['sku' => 'DEL-001', 'present' => 0]);
    }

    public function test_idempotent_second_run(): void
    {
        $payload = ['products' => [
            ['sku' => 'IDEM-001', 'name' => 'Test', 'brand' => 'B', 'price_kzt' => 100.0, 'quantity' => 1, 'available' => true],
        ]];

        $this->withHeaders($this->auth())->postJson('/api/catalog/products', $payload)->assertOk();
        $this->withHeaders($this->auth())->postJson('/api/catalog/products', $payload)->assertOk();

        $this->assertSame(1, DB::table('products')->where('sku', 'IDEM-001')->count());
        $this->assertSame(1, DB::table('kaspi_work_queue')->where('sku', 'IDEM-001')->count());
    }

    public function test_stock_pp3_created_and_updated(): void
    {
        $this->withHeaders($this->auth())
            ->postJson('/api/catalog/products', ['products' => [
                ['sku' => 'STOCK-001', 'name' => 'T', 'brand' => 'B', 'price_kzt' => 1.0, 'quantity' => 10, 'available' => true, 'stock_state' => 'in_stock'],
            ]])
            ->assertOk();

        $row = DB::table('stock_pp3')->where('sku', 'STOCK-001')->first();
        $this->assertNotNull($row);
        $this->assertSame(10, $row->quantity);
        $this->assertSame('in_stock', $row->state);
        $this->assertSame(1, $row->present_export);

        // Update quantity
        $this->withHeaders($this->auth())
            ->postJson('/api/catalog/products', ['products' => [
                ['sku' => 'STOCK-001', 'name' => 'T', 'brand' => 'B', 'price_kzt' => 1.0, 'quantity' => 0, 'available' => false, 'stock_state' => 'out_of_stock'],
            ]])
            ->assertOk();

        $row = DB::table('stock_pp3')->where('sku', 'STOCK-001')->first();
        $this->assertSame(0, $row->quantity);
        $this->assertSame('out_of_stock', $row->state);
    }

    public function test_deletions_only_allowed(): void
    {
        $this->seedProduct('DEL-002');

        $this->withHeaders($this->auth())
            ->postJson('/api/catalog/products', ['products' => [], 'deletions' => ['DEL-002']])
            ->assertOk()
            ->assertJson(['deleted' => 1]);
    }

    // ─── Validation ───────────────────────────────────────────────────────────

    public function test_validation_empty_body_rejected(): void
    {
        $this->withHeaders($this->auth())
            ->postJson('/api/catalog/products', ['products' => [], 'deletions' => []])
            ->assertStatus(422);
    }

    public function test_validation_missing_required_field(): void
    {
        $this->withHeaders($this->auth())
            ->postJson('/api/catalog/products', ['products' => [
                ['sku' => 'X-001', 'name' => 'Test', 'brand' => 'B', 'price_kzt' => 1.0],
                // missing quantity and available
            ]])
            ->assertStatus(422);
    }

    public function test_validation_whitespace_sku_rejected(): void
    {
        // TrimStrings converts '   ' to '' which fails the !$p['sku'] check
        $this->withHeaders($this->auth())
            ->postJson('/api/catalog/products', ['products' => [
                ['sku' => '   ', 'name' => 'Test', 'brand' => 'B', 'price_kzt' => 1.0, 'quantity' => 1, 'available' => true],
            ]])
            ->assertStatus(422);
    }

    public function test_validation_too_many_products_rejected(): void
    {
        $rows = [];
        for ($i = 0; $i < 501; $i++) {
            $rows[] = ['sku' => "SKU-$i", 'name' => 'T', 'brand' => 'B', 'price_kzt' => 1.0, 'quantity' => 1, 'available' => true];
        }
        $this->withHeaders($this->auth())
            ->postJson('/api/catalog/products', ['products' => $rows])
            ->assertStatus(422);
    }

    // ─── POST /api/media/images ───────────────────────────────────────────────

    public function test_upload_valid_jpeg(): void
    {
        $this->call('POST', '/api/media/images?filename=' . self::JPEG_FILENAME,
            [], [], [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token, 'CONTENT_TYPE' => 'application/octet-stream'],
            $this->makeJpeg())
            ->assertOk()
            ->assertJson(['stored' => self::JPEG_FILENAME]);

        $path = storage_path('app/public/media/images/' . self::JPEG_FILENAME);
        $this->assertFileExists($path);
        @unlink($path);
    }

    public function test_upload_rejects_invalid_filename(): void
    {
        $this->call('POST', '/api/media/images?filename=../../etc/passwd',
            [], [], [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token, 'CONTENT_TYPE' => 'application/octet-stream'],
            $this->makeJpeg())
            ->assertStatus(422);
    }

    public function test_upload_rejects_invalid_magic_bytes(): void
    {
        $this->call(
            'POST',
            '/api/media/images?filename=' . self::JPEG_FILENAME,
            [], [], [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token, 'CONTENT_TYPE' => 'application/octet-stream'],
            'this is not an image'
        )->assertStatus(422);
    }

    public function test_upload_overwrites_existing(): void
    {
        $dir  = storage_path('app/public/media/images');
        @mkdir($dir, 0755, true);
        file_put_contents($dir . '/' . self::JPEG_FILENAME, 'old content');

        $jpeg = $this->makeJpeg();
        $this->call('POST', '/api/media/images?filename=' . self::JPEG_FILENAME,
            [], [], [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token, 'CONTENT_TYPE' => 'application/octet-stream'],
            $jpeg)
            ->assertOk();

        $path = $dir . '/' . self::JPEG_FILENAME;
        $this->assertSame($jpeg, file_get_contents($path));
        @unlink($path);
    }

    // ─── GET /media/images/{filename} ─────────────────────────────────────────

    public function test_serve_existing_image(): void
    {
        $dir  = storage_path('app/public/media/images');
        @mkdir($dir, 0755, true);
        $jpeg = $this->makeJpeg();
        file_put_contents($dir . '/' . self::JPEG_FILENAME, $jpeg);

        $resp = $this->get('/media/images/' . self::JPEG_FILENAME);
        $resp->assertOk();
        $cc = $resp->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cc);
        $this->assertStringContainsString('max-age=31536000', $cc);

        @unlink($dir . '/' . self::JPEG_FILENAME);
    }

    public function test_serve_404_for_missing_file(): void
    {
        @unlink(storage_path('app/public/media/images/' . self::JPEG_FILENAME));
        $this->get('/media/images/' . self::JPEG_FILENAME)
            ->assertStatus(404);
    }

    public function test_serve_404_for_invalid_filename(): void
    {
        $this->get('/media/images/../../etc/passwd')
            ->assertStatus(404);
    }

    // ─── POST /api/kaspi/content with own-media images ────────────────────────

    public function test_content_accepts_own_media_images(): void
    {
        $this->seedProduct('IMG-001');
        $this->seedLookup('IMG-001', 'https://kaspi.kz/shop/p/img-product-99999999/');

        $appUrl  = rtrim(config('app.url', 'http://localhost'), '/');
        $imgUrl  = $appUrl . '/media/images/' . self::JPEG_FILENAME;
        $payload = $this->validContentPayload('IMG-001', 'https://kaspi.kz/shop/p/img-product-99999999/');
        $payload['images'] = [$imgUrl];

        $this->withHeaders($this->auth())
            ->postJson('/api/kaspi/content', $payload)
            ->assertOk();

        $row    = DB::table('kaspi_content')->where('sku', 'IMG-001')->first();
        $photos = json_decode($row->photos_json, true);
        $this->assertSame(['/media/images/' . self::JPEG_FILENAME], $photos);
    }

    public function test_content_rejects_mixed_cdn_and_own_media(): void
    {
        $this->seedProduct('MIX-001');
        $this->seedLookup('MIX-001', 'https://kaspi.kz/shop/p/mix-product-11111111/');

        $appUrl  = rtrim(config('app.url', 'http://localhost'), '/');
        $payload = $this->validContentPayload('MIX-001', 'https://kaspi.kz/shop/p/mix-product-11111111/');
        $payload['images'] = [
            'https://resources.cdn-kaspi.kz/img/m/p/h3c/h80/14000000.jpg',
            $appUrl . '/media/images/' . self::JPEG_FILENAME,
        ];

        $this->withHeaders($this->auth())
            ->postJson('/api/kaspi/content', $payload)
            ->assertStatus(422);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function seedProduct(string $sku): void
    {
        DB::table('source_categories')->insertOrIgnore([
            'id' => 'test-cat', 'name' => 'Test', 'path' => 'Test', 'present' => 1,
        ]);
        DB::table('products')->insertOrIgnore([
            'sku'                  => $sku,
            'source_offer_id'      => $sku,
            'name'                 => "Product $sku",
            'brand'                => 'TestBrand',
            'price_kzt'            => '1000.00',
            'quantity'             => 1,
            'available'            => 1,
            'source_category_id'   => 'test-cat',
            'source_category_path' => 'Test',
            'source_description'   => '',
            'source_photos_json'   => '[]',
            'present'              => 1,
            'last_imported_at'     => now(),
        ]);
    }

    private function seedLookup(string $sku, string $url): void
    {
        DB::table('kaspi_lookup')->insert([
            'sku'        => $sku,
            'partner_id' => 'Avtoximiya',
            'city_id'    => '750000000',
            'status'     => 'resolved',
            'url'        => $url,
            'detail'     => '',
            'frame_url'  => 'https://kaspi.kz/shop/kaspibutton/frame/?merchantSku=' . urlencode($sku),
            'checked_at' => now(),
            'attempts'   => 1,
        ]);
    }

    private function validContentPayload(string $sku, string $url): array
    {
        return [
            'sku'           => $sku,
            'url'           => $url,
            'status'        => 'pending_category',
            'description'   => 'Test description',
            'attributes'    => [['name' => 'Color', 'value' => 'Red']],
            'images'        => [],
            'breadcrumbs'   => [],
            'category_path' => [],
            'detail'        => 'Full category path unavailable',
            'source_sha256' => 'abc123def456abc123def456abc123def456abc123def456abc123def456abc1',
        ];
    }

    private function makeJpeg(): string
    {
        // Minimal valid 1×1 white JPEG — no GD required
        return "\xff\xd8\xff\xe0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00"
             . "\xff\xdb\x00C\x00\x08\x06\x06\x07\x06\x05\x08\x07\x07\x07\x09\x09"
             . "\x08\x0a\x0c\x14\x0d\x0c\x0b\x0b\x0c\x19\x12\x13\x0f\x14\x1d\x1a"
             . "\x1f\x1e\x1d\x1a\x1c\x1c\x20\x24\x2e\x27\x20\x22\x2c\x23\x1c\x1c"
             . "\x28\x37\x29\x2c\x30\x31\x34\x34\x34\x1f\x27\x39\x3d\x38\x32\x3c"
             . "\x2e\x33\x34\x32\xff\xc0\x00\x0b\x08\x00\x01\x00\x01\x01\x01\x11"
             . "\x00\xff\xc4\x00\x1f\x00\x00\x01\x05\x01\x01\x01\x01\x01\x01\x00"
             . "\x00\x00\x00\x00\x00\x00\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09"
             . "\x0a\x0b\xff\xc4\x00\xb5\x10\x00\x02\x01\x03\x03\x02\x04\x03\x05"
             . "\x05\x04\x04\x00\x00\x01}\x01\x02\x03\x00\x04\x11\x05\x12!1A\x06"
             . "\x13Qa\x07\"q\x142\x81\x91\xa1\x08#B\xb1\xc1\x15R\xd1\xf0$3br"
             . "\x82\x09\x0a\x16\x17\x18\x19\x1a%&'()*456789:CDEFGHIJSTUVWXYZ"
             . "cdefghijstuvwxyz\x83\x84\x85\x86\x87\x88\x89\x8a\x92\x93\x94\x95"
             . "\x96\x97\x98\x99\x9a\xa2\xa3\xa4\xa5\xa6\xa7\xa8\xa9\xaa\xb2\xb3"
             . "\xb4\xb5\xb6\xb7\xb8\xb9\xba\xc2\xc3\xc4\xc5\xc6\xc7\xc8\xc9\xca"
             . "\xd2\xd3\xd4\xd5\xd6\xd7\xd8\xd9\xda\xe1\xe2\xe3\xe4\xe5\xe6\xe7"
             . "\xe8\xe9\xea\xf1\xf2\xf3\xf4\xf5\xf6\xf7\xf8\xf9\xfa\xff\xda\x00"
             . "\x08\x01\x01\x00\x00?\x00\xfb\xd4P\x00\x00\x00\x1f\xff\xd9";
    }
}
