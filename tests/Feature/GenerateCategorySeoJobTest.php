<?php

namespace Tests\Feature;

use App\Jobs\GenerateCategorySeoJob;
use App\Models\KaspiCategoryOverride;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Tests for GenerateCategorySeoJob (NB-SEO-07).
 * Uses MockSeoAiProvider bound via service provider — no paid OpenAI calls.
 */
class GenerateCategorySeoJobTest extends TestCase
{
    use RefreshDatabase;

    private function seedCategory(string $id, string $name, ?string $parentId = null): void
    {
        DB::table('kaspi_categories')->insertOrIgnore([
            'id'        => $id,
            'name'      => $name,
            'path'      => $parentId ? "Root > {$name}" : $name,
            'parent_id' => $parentId,
            'source_id' => $id,
        ]);
    }

    private function seedBatch(array $overrides = []): SeoGenerationBatch
    {
        return SeoGenerationBatch::create(array_merge([
            'type'        => 'category',
            'status'      => 'running',
            'total_items' => 1,
        ], $overrides));
    }

    // ─── Core job behavior ───────────────────────────────────────────────────

    public function test_job_generates_draft_seo_for_category(): void
    {
        $this->seedCategory('cat-001', 'Холодильники');

        $job = new GenerateCategorySeoJob('cat-001');
        $job->handle(app(SeoGenerationService::class));

        $override = KaspiCategoryOverride::where('category_id', 'cat-001')->first();
        $this->assertNotNull($override);
        $this->assertNotEmpty($override->draft_seo_title);
        $this->assertSame('draft', $override->seo_status);
    }

    public function test_job_saves_to_draft_not_live_columns(): void
    {
        $this->seedCategory('cat-002', 'Микроволновки');

        $job = new GenerateCategorySeoJob('cat-002');
        $job->handle(app(SeoGenerationService::class));

        $override = KaspiCategoryOverride::where('category_id', 'cat-002')->first();

        // Draft columns filled
        $this->assertNotEmpty($override->draft_seo_title);
        // Live columns NOT touched
        $this->assertNull($override->seo_title);
        $this->assertNull($override->meta_description);
        $this->assertNull($override->h1);
    }

    public function test_job_increments_batch_success_count(): void
    {
        $this->seedCategory('cat-003', 'Духовые шкафы');
        $batch = $this->seedBatch();

        $job = new GenerateCategorySeoJob('cat-003', false, $batch->id);
        $job->handle(app(SeoGenerationService::class));

        $this->assertSame(1, (int) $batch->fresh()->success_count);
    }

    public function test_job_skips_published_when_not_forced(): void
    {
        $this->seedCategory('cat-004', 'Варочные панели');
        DB::table('kaspi_category_overrides')->insert([
            'category_id'  => 'cat-004',
            'seo_title'    => 'Published Title',
            'seo_status'   => 'published',
            'updated_at'   => now(),
            'created_at'   => now(),
        ]);

        $batch = $this->seedBatch(['total_items' => 1]);

        $job = new GenerateCategorySeoJob('cat-004', false, $batch->id);
        $job->handle(app(SeoGenerationService::class));

        $this->assertSame(1, (int) $batch->fresh()->skipped_count);
        // Live SEO not changed
        $override = KaspiCategoryOverride::where('category_id', 'cat-004')->first();
        $this->assertSame('Published Title', $override->seo_title);
    }

    public function test_job_overwrites_published_when_forced(): void
    {
        $this->seedCategory('cat-005', 'Посудомоечные машины');
        DB::table('kaspi_category_overrides')->insert([
            'category_id' => 'cat-005',
            'seo_title'   => 'Old Title',
            'seo_status'  => 'published',
            'updated_at'  => now(),
            'created_at'  => now(),
        ]);

        $batch = $this->seedBatch();

        $job = new GenerateCategorySeoJob('cat-005', true, $batch->id);
        $job->handle(app(SeoGenerationService::class));

        $this->assertSame(1, (int) $batch->fresh()->success_count);
        $override = KaspiCategoryOverride::where('category_id', 'cat-005')->first();
        $this->assertNotEmpty($override->draft_seo_title);
    }

    public function test_job_skips_when_batch_is_cancelled(): void
    {
        $this->seedCategory('cat-006', 'Стиральные машины');
        $batch = $this->seedBatch(['status' => 'cancelled']);

        $job = new GenerateCategorySeoJob('cat-006', false, $batch->id);
        $job->handle(app(SeoGenerationService::class));

        $this->assertSame(1, (int) $batch->fresh()->skipped_count);
        $this->assertNull(KaspiCategoryOverride::where('category_id', 'cat-006')->first());
    }

    public function test_job_increments_error_count_on_failure(): void
    {
        // Category does not exist — service throws RuntimeException
        $batch = $this->seedBatch();

        $job = new GenerateCategorySeoJob('nonexistent-cat-999', false, $batch->id);
        try {
            $job->handle(app(SeoGenerationService::class));
        } catch (\Throwable) {
            // Expected — job re-throws after incrementing error count
        }

        $this->assertSame(1, (int) $batch->fresh()->error_count);
    }

    // ─── GenerateCategorySeoJob unique ID ───────────────────────────────────

    public function test_unique_id_is_stable(): void
    {
        $job = new GenerateCategorySeoJob('cat-unique-test');
        $this->assertSame('seo-category-cat-unique-test', $job->uniqueId());
    }

    // ─── SeoGenerationService::generateForCategory richer context ───────────

    public function test_generate_for_category_persists_warnings_from_mock(): void
    {
        $this->seedCategory('cat-warn-01', 'Тест категория');

        app(SeoGenerationService::class)->generateForCategory('cat-warn-01');

        $override = KaspiCategoryOverride::where('category_id', 'cat-warn-01')->first();
        $this->assertNotNull($override);
        // MockSeoAiProvider always adds one warning
        $warnings = $override->ai_warnings;
        $this->assertIsArray($warnings);
        $this->assertNotEmpty($warnings);
    }

    public function test_generate_for_category_sets_seo_status_to_draft(): void
    {
        $this->seedCategory('cat-status-01', 'Статусная категория');

        app(SeoGenerationService::class)->generateForCategory('cat-status-01');

        $override = KaspiCategoryOverride::where('category_id', 'cat-status-01')->first();
        $this->assertSame('draft', $override->seo_status);
    }

    // ─── Batch type tracking ─────────────────────────────────────────────────

    public function test_batch_type_category_is_persisted(): void
    {
        $batch = SeoGenerationBatch::create([
            'type'        => 'category',
            'status'      => 'pending',
            'total_items' => 5,
        ]);

        $this->assertSame('category', $batch->type);
        $this->assertDatabaseHas('seo_generation_batches', [
            'id'   => $batch->id,
            'type' => 'category',
        ]);
    }
}
