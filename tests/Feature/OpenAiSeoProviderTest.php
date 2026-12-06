<?php

namespace Tests\Feature;

use App\Models\AiUsageLog;
use App\Models\ProductSeoOverride;
use App\Models\SeoAiSetting;
use App\Services\Seo\OpenAiSeoProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Verifies OpenAI Chat Completions payload and error handling.
 * Uses Http::fake — no real API calls, no cost.
 */
class OpenAiSeoProviderTest extends TestCase
{
    use RefreshDatabase;

    private function seedSettings(): void
    {
        DB::table('seo_ai_settings')->updateOrInsert(['id' => 1], [
            'provider'            => 'openai',
            'model'               => 'gpt-4o-mini',
            'max_tokens'          => 1200,
            'timeout_seconds'     => 45,
            'retries'             => 1,
            'concurrent_requests' => 1,
            'daily_limit_usd'     => 0,
            'monthly_limit_usd'   => 0,
            'job_limit_usd'       => 0,
            'batch_size'          => 25,
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);
        // Store an encrypted dummy key so resolvedApiKey() returns non-empty
        $s          = SeoAiSetting::find(1);
        $s->api_key = 'sk-test-key-for-unit-tests';
        $s->save();
    }

    private function validOpenAiResponse(array $overrides = []): array
    {
        $payload = array_merge([
            'seo_title'             => 'Test SEO Title — NetBazar',
            'meta_description'      => 'Test meta description для товара.',
            'h1'                    => 'Test Product H1',
            'editorial_description' => 'Подробное редакционное описание товара.',
            'primary_keyword'       => 'test product keyword',
            'secondary_keywords'    => ['secondary kw 1', 'secondary kw 2'],
            'search_intent'         => 'commercial',
            'warnings'              => [],
            'missing_information'   => [],
        ], $overrides);

        return [
            'choices' => [[
                'message'       => ['content' => json_encode($payload), 'role' => 'assistant'],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 180],
        ];
    }

    // ── 1. JSON Schema structural correctness ─────────────────────────────────

    public function test_response_schema_all_properties_listed_in_required(): void
    {
        $reflection  = new \ReflectionClass(OpenAiSeoProvider::class);
        $schema      = $reflection->getConstant('RESPONSE_SCHEMA');
        $propKeys    = array_keys($schema['properties']);
        $reqKeys     = $schema['required'];

        sort($propKeys);
        sort($reqKeys);

        $this->assertEquals($propKeys, $reqKeys,
            'All properties must appear in required for OpenAI Structured Outputs strict=true. '
            . 'Missing: ' . implode(', ', array_diff($propKeys, $reqKeys)));
    }

    public function test_response_schema_additional_properties_false(): void
    {
        $reflection = new \ReflectionClass(OpenAiSeoProvider::class);
        $schema     = $reflection->getConstant('RESPONSE_SCHEMA');

        $this->assertFalse($schema['additionalProperties'],
            'additionalProperties must be false for Structured Outputs');
    }

    public function test_response_schema_array_items_are_typed(): void
    {
        $reflection = new \ReflectionClass(OpenAiSeoProvider::class);
        $schema     = $reflection->getConstant('RESPONSE_SCHEMA');

        foreach ($schema['properties'] as $key => $prop) {
            if (($prop['type'] ?? '') === 'array') {
                $this->assertArrayHasKey('items', $prop,
                    "Array property '{$key}' must define items");
                $this->assertArrayHasKey('type', $prop['items'],
                    "items for '{$key}' must have a type");
            }
        }
    }

    // ── 2. Actual HTTP payload via Http::fake ──────────────────────────────────

    public function test_actual_payload_uses_json_schema_response_format(): void
    {
        $this->seedSettings();
        Http::fake(['https://api.openai.com/*' => Http::response($this->validOpenAiResponse(), 200)]);

        $provider = new OpenAiSeoProvider();
        $provider->generateProductSeo(['name' => 'Widget', 'sku' => 'W-01']);

        Http::assertSent(function (Request $req) {
            $body = $req->data();
            $this->assertEquals('json_schema', $body['response_format']['type'],
                'response_format.type must be json_schema');
            $this->assertTrue($body['response_format']['json_schema']['strict'],
                'json_schema.strict must be true');
            $this->assertEquals('product_seo', $body['response_format']['json_schema']['name']);
            return true;
        });
    }

    public function test_actual_payload_schema_has_all_required_fields(): void
    {
        $this->seedSettings();
        Http::fake(['https://api.openai.com/*' => Http::response($this->validOpenAiResponse(), 200)]);

        $provider = new OpenAiSeoProvider();
        $provider->generateProductSeo(['name' => 'Widget', 'sku' => 'W-01']);

        Http::assertSent(function (Request $req) {
            $schema   = $req->data()['response_format']['json_schema']['schema'];
            $propKeys = array_keys($schema['properties']);
            $reqKeys  = $schema['required'];
            sort($propKeys);
            sort($reqKeys);

            $this->assertEquals($propKeys, $reqKeys,
                'Sent schema: required must list ALL properties');
            $this->assertFalse($schema['additionalProperties'],
                'Sent schema: additionalProperties must be false');
            return true;
        });
    }

    public function test_actual_payload_includes_category_and_brand(): void
    {
        $this->seedSettings();
        Http::fake(['https://api.openai.com/*' => Http::response($this->validOpenAiResponse(), 200)]);

        $provider = new OpenAiSeoProvider();
        $provider->generateProductSeo([
            'name'              => 'Холодильник LG',
            'sku'               => 'LG-001',
            'brand'             => 'LG',
            'category'          => 'Холодильники',
            'category_path'     => 'Бытовая техника > Холодильники',
            'manual_categories' => ['Техника для кухни'],
            'attributes'        => ['Объём' => '300 л', 'Цвет' => 'Серебристый'],
        ]);

        Http::assertSent(function (Request $req) {
            $userMsg = collect($req->data()['messages'])->firstWhere('role', 'user')['content'];

            $this->assertStringContainsString('Холодильники', $userMsg, 'Category must appear in prompt');
            $this->assertStringContainsString('LG', $userMsg, 'Real brand must appear in prompt');
            $this->assertStringContainsString('Бытовая техника', $userMsg, 'Category path must appear');
            $this->assertStringContainsString('Техника для кухни', $userMsg, 'Manual categories must appear');
            $this->assertStringContainsString('Объём', $userMsg, 'Attributes must appear');
            return true;
        });
    }

    public function test_no_brand_is_excluded_from_prompt(): void
    {
        $this->seedSettings();
        Http::fake(['https://api.openai.com/*' => Http::response($this->validOpenAiResponse(), 200)]);

        $provider = new OpenAiSeoProvider();
        $provider->generateProductSeo([
            'name'  => 'Generic Widget',
            'sku'   => 'GW-01',
            'brand' => 'No brand',
        ]);

        Http::assertSent(function (Request $req) {
            $userMsg = collect($req->data()['messages'])->firstWhere('role', 'user')['content'];
            $this->assertStringNotContainsString('No brand', $userMsg,
                '"No brand" must never appear in the prompt sent to AI');
            return true;
        });
    }

    public function test_missing_manual_categories_does_not_crash(): void
    {
        $this->seedSettings();
        Http::fake(['https://api.openai.com/*' => Http::response($this->validOpenAiResponse(), 200)]);

        $provider = new OpenAiSeoProvider();
        $result   = $provider->generateProductSeo([
            'name'  => 'Widget Without Cat',
            'sku'   => 'WC-01',
            'brand' => 'No brand',
            // no category, no manual_categories
        ]);

        $this->assertNotEmpty($result['seo_title']);
    }

    // ── 3. Error handling ─────────────────────────────────────────────────────

    public function test_http_400_does_not_retry(): void
    {
        $this->seedSettings();
        $callCount = 0;

        Http::fake([
            'https://api.openai.com/*' => function () use (&$callCount) {
                $callCount++;
                return Http::response(['error' => ['message' => 'Invalid schema']], 400);
            },
        ]);

        $provider = new OpenAiSeoProvider();

        try {
            $provider->generateProductSeo(['name' => 'Widget', 'sku' => 'W-01']);
        } catch (\RuntimeException) {}

        $this->assertEquals(1, $callCount,
            'HTTP 400 must not trigger retries — it is a code defect, not a transient error');
    }

    public function test_http_400_error_message_is_human_readable(): void
    {
        $this->seedSettings();
        Http::fake([
            'https://api.openai.com/*' => Http::response([
                'error' => ['message' => "Invalid schema for 'product_seo': 'required' is required"],
            ], 400),
        ]);

        $provider = new OpenAiSeoProvider();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/400.*Invalid schema/i');

        $provider->generateProductSeo(['name' => 'Widget', 'sku' => 'W-01']);
    }

    public function test_http_429_retries_once(): void
    {
        $this->seedSettings();
        $callCount = 0;

        Http::fake([
            'https://api.openai.com/*' => function () use (&$callCount) {
                $callCount++;
                if ($callCount === 1) {
                    return Http::response(['error' => ['message' => 'rate limit']], 429);
                }
                return Http::response($this->validOpenAiResponse(), 200);
            },
        ]);

        $provider = new OpenAiSeoProvider();
        $result   = $provider->generateProductSeo(['name' => 'Widget', 'sku' => 'W-01']);

        $this->assertEquals(2, $callCount, 'HTTP 429 must trigger exactly one retry');
        $this->assertNotEmpty($result['seo_title']);
    }

    public function test_refusal_throws_descriptive_exception(): void
    {
        $this->seedSettings();
        Http::fake([
            'https://api.openai.com/*' => Http::response([
                'choices' => [[
                    'message'       => ['content' => null, 'refusal' => 'I cannot generate SEO for this.'],
                    'finish_reason' => 'refusal',
                ]],
                'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 10],
            ], 200),
        ]);

        $provider = new OpenAiSeoProvider();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/отказался/i');

        $provider->generateProductSeo(['name' => 'Widget', 'sku' => 'W-01']);
    }

    public function test_finish_reason_length_throws_descriptive_exception(): void
    {
        $this->seedSettings();
        Http::fake([
            'https://api.openai.com/*' => Http::response([
                'choices' => [[
                    'message'       => ['content' => '{"seo_title":"cut'],
                    'finish_reason' => 'length',
                ]],
                'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 1200],
            ], 200),
        ]);

        $provider = new OpenAiSeoProvider();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/length/i');

        $provider->generateProductSeo(['name' => 'Widget', 'sku' => 'W-01']);
    }

    public function test_invalid_json_response_throws_exception(): void
    {
        $this->seedSettings();
        Http::fake([
            'https://api.openai.com/*' => Http::response([
                'choices' => [[
                    'message'       => ['content' => 'not valid json at all!!!'],
                    'finish_reason' => 'stop',
                ]],
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 10],
            ], 200),
        ]);

        $provider = new OpenAiSeoProvider();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/не-JSON/i');

        $provider->generateProductSeo(['name' => 'Widget', 'sku' => 'W-01']);
    }

    // ── 4. Result contract ────────────────────────────────────────────────────

    public function test_valid_response_returns_all_contract_fields(): void
    {
        $this->seedSettings();
        Http::fake(['https://api.openai.com/*' => Http::response($this->validOpenAiResponse(), 200)]);

        $provider = new OpenAiSeoProvider();
        $result   = $provider->generateProductSeo([
            'name'  => 'Test Widget',
            'sku'   => 'TW-01',
            'brand' => 'Samsung',
        ]);

        foreach (['seo_title', 'meta_description', 'h1', 'editorial_description',
                  'primary_keyword', 'secondary_keywords', 'search_intent',
                  'warnings', 'missing_information'] as $key) {
            $this->assertArrayHasKey($key, $result, "Result must contain '{$key}'");
        }
        $this->assertIsArray($result['secondary_keywords']);
        $this->assertIsArray($result['warnings']);
        $this->assertIsArray($result['missing_information']);
    }

    public function test_error_does_not_persist_seo_override(): void
    {
        $this->seedSettings();
        $this->seedProduct('ERR-01');

        Http::fake(['https://api.openai.com/*' => Http::response(['error' => ['message' => 'server error']], 500)]);

        $provider = new OpenAiSeoProvider();

        try {
            $provider->generateProductSeo(['name' => 'Widget', 'sku' => 'ERR-01']);
        } catch (\RuntimeException) {}

        $this->assertNull(ProductSeoOverride::find('ERR-01'),
            'Failed generation must not create or modify an SEO override');
    }

    public function test_generation_does_not_modify_published_seo_on_error(): void
    {
        $this->seedSettings();
        $this->seedProduct('PUB-01');

        ProductSeoOverride::create([
            'sku'       => 'PUB-01',
            'seo_title' => 'Published Title — Must Stay',
            'status'    => 'published',
        ]);

        Http::fake(['https://api.openai.com/*' => Http::response(['error' => ['message' => 'error']], 500)]);

        $provider = new OpenAiSeoProvider();

        try {
            $provider->generateProductSeo(['name' => 'Widget', 'sku' => 'PUB-01']);
        } catch (\RuntimeException) {}

        $override = ProductSeoOverride::find('PUB-01');
        $this->assertEquals('Published Title — Must Stay', $override->seo_title,
            'Published SEO must not be modified when generation fails');
    }

    // ── 5. Category-aware SeoGenerationService ────────────────────────────────

    public function test_generation_service_includes_manual_categories_in_product_data(): void
    {
        $this->seedProduct('MC-01');

        // Create a manual category and assign to product
        $catId = DB::table('manual_categories')->insertGetId([
            'name'      => 'Техника для кухни',
            'slug'      => 'tehnika-dlya-kuhni',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_manual_categories')->insert([
            'sku'                => 'MC-01',
            'manual_category_id' => $catId,
            'sort_order'         => 0,
        ]);

        // Bind a capturing fake provider
        $capturedData = null;
        $this->app->bind(\App\Services\Seo\SeoAiProvider::class, function () use (&$capturedData) {
            return new class($capturedData) implements \App\Services\Seo\SeoAiProvider {
                public function __construct(private &$captured) {}
                public function generateProductSeo(array $d, ?\Closure $cancelCheck = null): array {
                    $this->captured = $d;
                    return [
                        'seo_title' => 'T', 'meta_description' => 'D', 'h1' => 'H',
                        'editorial_description' => 'E', 'primary_keyword' => 'k',
                        'secondary_keywords' => [], 'search_intent' => 'commercial',
                        'warnings' => [], 'missing_information' => [],
                    ];
                }
                public function generateCategorySeo(array $d, ?\Closure $cancelCheck = null): array {
                    return ['seo_title' => '', 'meta_description' => '', 'h1' => '',
                        'editorial_description' => '', 'primary_keyword' => '',
                        'secondary_keywords' => [], 'search_intent' => 'commercial',
                        'warnings' => [], 'missing_information' => []];
                }
            };
        });

        $service = $this->app->make(\App\Services\Seo\SeoGenerationService::class);
        $service->generateForSku('MC-01');

        $this->assertNotNull($capturedData, 'Provider must have been called');
        $this->assertContains('Техника для кухни', $capturedData['manual_categories'],
            'Manual categories must be included in productData sent to AI');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function seedProduct(string $sku): void
    {
        DB::table('source_categories')->insertOrIgnore([
            'id' => 'sc-test', 'name' => 'Test', 'path' => 'Test', 'present' => 1,
        ]);
        DB::table('products')->insertOrIgnore([
            'sku'                  => $sku,
            'source_offer_id'      => $sku,
            'name'                 => 'Test Product ' . $sku,
            'brand'                => 'TestBrand',
            'price_kzt'            => '15000.00',
            'quantity'             => 5,
            'available'            => 1,
            'source_category_id'   => 'sc-test',
            'source_category_path' => 'Test',
            'source_description'   => '',
            'source_photos_json'   => '[]',
            'present'              => 1,
            'last_imported_at'     => now(),
        ]);
    }
}
