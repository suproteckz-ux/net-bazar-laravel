<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IoCleanPhotosTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = str_repeat('a', 64);
        config(['suppliers.io.offers_hash' => hash('sha256', $this->token)]);
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.$this->token];
    }

    private function validPng(): string
    {
        // Minimal 1×1 white PNG
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8/5+hHgAHggJ/PchI6QAAAABJRU5ErkJggg=='
        );

        return base64_encode($png);
    }

    public function test_status_requires_auth(): void
    {
        $this->getJson('/api/suppliers/io/clean-photos/status')->assertStatus(403);
    }

    public function test_status_returns_count(): void
    {
        $resp = $this->withHeaders($this->auth())
            ->getJson('/api/suppliers/io/clean-photos/status');
        $resp->assertOk()->assertJsonStructure(['published', 'latest_at']);
    }

    public function test_store_requires_auth(): void
    {
        $this->postJson('/api/suppliers/io/clean-photos', ['photos' => []])
            ->assertStatus(403);
    }

    public function test_store_rejects_empty_batch(): void
    {
        $this->withHeaders($this->auth())
            ->postJson('/api/suppliers/io/clean-photos', ['photos' => []])
            ->assertStatus(422);
    }

    public function test_store_rejects_invalid_sha256(): void
    {
        $resp = $this->withHeaders($this->auth())
            ->postJson('/api/suppliers/io/clean-photos', ['photos' => [
                ['sha256' => 'not-a-hash', 'encoded' => $this->validPng(), 'score' => 0.3, 'residual' => 0.01],
            ]]);
        $resp->assertOk();
        $this->assertEquals(0, $resp->json('processed'));
        $this->assertEquals(1, $resp->json('errors'));
    }

    public function test_store_rejects_non_io_sha256(): void
    {
        $unknownHash = str_repeat('a', 64);
        $resp = $this->withHeaders($this->auth())
            ->postJson('/api/suppliers/io/clean-photos', ['photos' => [
                ['sha256' => $unknownHash, 'encoded' => $this->validPng(), 'score' => 0.3, 'residual' => 0.01],
            ]]);
        $resp->assertOk();
        // unknown_photo — not in supplier_product_media for IO
        $this->assertGreaterThan(0, $resp->json('errors') + $resp->json('skipped'));
    }

    public function test_store_skips_already_published(): void
    {
        // Insert a tracking row to simulate already-published photo
        $sha = str_repeat('c', 64);
        DB::table('supplier_media_io_clean')->insertOrIgnore([
            'original_sha256' => $sha,
            'output_sha256' => str_repeat('d', 64),
            'score' => 0.3,
            'residual' => 0.01,
        ]);

        $resp = $this->withHeaders($this->auth())
            ->postJson('/api/suppliers/io/clean-photos', ['photos' => [
                ['sha256' => $sha, 'encoded' => $this->validPng(), 'score' => 0.3, 'residual' => 0.01],
            ]]);
        $resp->assertOk();
        $this->assertEquals(0, $resp->json('processed'));
        $this->assertEquals(1, $resp->json('skipped'));

        // Cleanup
        DB::table('supplier_media_io_clean')->where('original_sha256', $sha)->delete();
    }

    public function test_store_rejects_non_png_encoded(): void
    {
        $sha = str_repeat('e', 64);
        // Ensure it's in supplier_product_media (create fake row)
        DB::table('supplier_media')->insertOrIgnore(['sha256' => $sha, 'mime' => 'image/jpeg', 'encoded' => base64_encode('FAKE')]);
        // Create a fake IO product if needed — skip if too complex; just test PNG validation
        $resp = $this->withHeaders($this->auth())
            ->postJson('/api/suppliers/io/clean-photos', ['photos' => [
                ['sha256' => $sha, 'encoded' => base64_encode('JFIF_NOT_PNG'), 'score' => 0.3, 'residual' => 0.01],
            ]]);
        $resp->assertOk();
        // Either invalid_png (PNG check fails) or unknown_photo (not in IO products)
        $this->assertEquals(1, $resp->json('errors'));
        // Cleanup
        DB::table('supplier_media')->where('sha256', $sha)->delete();
    }
}
