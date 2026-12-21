<?php

namespace Tests\Feature;

use App\Models\SeoAiSetting;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Tests for NB-SEO-07.1: mass publish actions, auto-publish flag, stats counters.
 * Uses MockSeoAiProvider — no paid OpenAI calls.
 */
class CategoryPublishActionsTest extends TestCase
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

    private function seedDraft(string $categoryId, bool $hasBlocking = false): void
    {
        DB::table('kaspi_category_overrides')->insertOrIgnore([
            'category_id'           => $categoryId,
            'draft_seo_title'       => "Черновик title {$categoryId}",
            'draft_meta_description'=> "Черновик desc {$categoryId}",
            'draft_h1'              => "Черновик h1 {$categoryId}",
            'draft_seo_text'        => "Черновик text {$categoryId}",
            'has_blocking_warnings' => $hasBlocking ? 1 : 0,
            'seo_status'            => 'draft',
            'created_at'            => now(),
            'updated_at'            => now(),
        ]);
    }

    // ─── publishCategoryDraft: service-level ─────────────────────────────────

    public function test_publish_draft_copies_to_live_fields(): void
    {
        $this->seedCategory('pub-01', 'Категория публикации');
        $this->seedDraft('pub-01');

        app(SeoGenerationService::class)->publishCategoryDraft('pub-01');

        $row = DB::table('kaspi_category_overrides')->where('category_id', 'pub-01')->first();
        $this->assertSame("Черновик title pub-01", $row->seo_title);
        $this->assertSame("Черновик desc pub-01", $row->meta_description);
        $this->assertSame("Черновик h1 pub-01", $row->h1);
        $this->assertSame('published', $row->seo_status);
        $this->assertNull($row->draft_seo_title);
    }

    public function test_publish_draft_clears_draft_columns(): void
    {
        $this->seedCategory('pub-02', 'Тест очистки черновика');
        $this->seedDraft('pub-02');

        app(SeoGenerationService::class)->publishCategoryDraft('pub-02');

        $row = DB::table('kaspi_category_overrides')->where('category_id', 'pub-02')->first();
        $this->assertNull($row->draft_seo_title);
        $this->assertNull($row->draft_meta_description);
        $this->assertNull($row->draft_h1);
        $this->assertNull($row->draft_seo_text);
    }

    public function test_publish_draft_throws_when_no_draft(): void
    {
        $this->seedCategory('pub-03', 'Нет черновика');
        DB::table('kaspi_category_overrides')->insertOrIgnore([
            'category_id' => 'pub-03',
            'seo_status'  => 'published',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $this->expectException(\RuntimeException::class);
        app(SeoGenerationService::class)->publishCategoryDraft('pub-03');
    }

    // ─── Mass publish: select all non-blocking drafts ────────────────────────

    public function test_mass_publish_skips_blocking_categories(): void
    {
        $this->seedCategory('mass-01', 'Нет предупреждений');
        $this->seedCategory('mass-02', 'Блокирующие');
        $this->seedDraft('mass-01', hasBlocking: false);
        $this->seedDraft('mass-02', hasBlocking: true);

        // Simulate mass publish: select all non-blocking drafts
        $drafts = DB::table('kaspi_category_overrides')
            ->whereNotNull('draft_seo_title')->where('draft_seo_title', '!=', '')
            ->where('has_blocking_warnings', false)
            ->pluck('category_id');

        $service = app(SeoGenerationService::class);
        foreach ($drafts as $id) {
            $service->publishCategoryDraft($id);
        }

        $published = DB::table('kaspi_category_overrides')
            ->where('seo_status', 'published')->count();
        $this->assertSame(1, $published);

        // Blocking one still has draft
        $blocking = DB::table('kaspi_category_overrides')
            ->where('category_id', 'mass-02')->first();
        $this->assertNotEmpty($blocking->draft_seo_title);
    }

    public function test_mass_publish_publishes_all_eligible(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->seedCategory("multi-{$i}", "Категория {$i}");
            $this->seedDraft("multi-{$i}", hasBlocking: false);
        }
        // One blocking
        $this->seedCategory('multi-6', 'Блокирующая');
        $this->seedDraft('multi-6', hasBlocking: true);

        $drafts = DB::table('kaspi_category_overrides')
            ->whereNotNull('draft_seo_title')->where('draft_seo_title', '!=', '')
            ->where('has_blocking_warnings', false)
            ->pluck('category_id');

        $service = app(SeoGenerationService::class);
        foreach ($drafts as $id) {
            $service->publishCategoryDraft($id);
        }

        $this->assertSame(5, DB::table('kaspi_category_overrides')->where('seo_status', 'published')->count());
        $this->assertSame(1, DB::table('kaspi_category_overrides')->whereNotNull('draft_seo_title')->count());
    }

    // ─── Auto-publish setting ────────────────────────────────────────────────

    public function test_auto_publish_off_leaves_draft(): void
    {
        $this->seedCategory('auto-01', 'Auto off test');

        // Ensure auto-publish is off
        SeoAiSetting::updateOrCreate([], ['auto_publish_categories_on_success' => false]);

        app(SeoGenerationService::class)->generateForCategory('auto-01');

        $row = DB::table('kaspi_category_overrides')->where('category_id', 'auto-01')->first();
        $this->assertNotNull($row);
        $this->assertNotEmpty($row->draft_seo_title);
        // Live SEO not set
        $this->assertEmpty($row->seo_title ?? '');
        $this->assertSame('draft', $row->seo_status);
    }

    public function test_store_name_is_valid_but_spliced_text_is_blocked(): void
    {
        $this->assertFalse(SeoGenerationService::hasBrokenText('Купить в NetBazar'));
        $this->assertTrue(SeoGenerationService::hasBrokenText('NetBazar купитьКупить'));
        $this->assertTrue(SeoGenerationService::hasBrokenText('buyBuy'));
        $this->assertTrue(SeoGenerationService::hasBrokenText('NetBazar.ть'));
    }

    public function test_auto_publish_on_publishes_non_blocking(): void
    {
        $this->seedCategory('auto-02', 'Auto on test');

        SeoAiSetting::updateOrCreate([], ['auto_publish_categories_on_success' => true]);

        app(SeoGenerationService::class)->generateForCategory('auto-02');

        $row = DB::table('kaspi_category_overrides')->where('category_id', 'auto-02')->first();
        $this->assertNotNull($row);
        // With mock provider — no blocking warnings, so auto-publish happens
        $this->assertNotEmpty($row->seo_title ?? '');
        $this->assertSame('published', $row->seo_status);
        // Draft cleared
        $this->assertEmpty($row->draft_seo_title ?? '');
    }

    // ─── No OpenAI during publish ────────────────────────────────────────────

    public function test_publish_draft_does_not_call_ai_provider(): void
    {
        $this->seedCategory('noai-01', 'No AI test');
        $this->seedDraft('noai-01');

        // Track whether mock is called; mock is already bound, but we can verify
        // by checking that no AI usage log entries were created
        $logsBefore = DB::table('ai_usage_logs')->count();

        app(SeoGenerationService::class)->publishCategoryDraft('noai-01');

        $this->assertSame($logsBefore, DB::table('ai_usage_logs')->count(), 'publishCategoryDraft must not call AI');
    }

    // ─── Stats widget counters ────────────────────────────────────────────────

    public function test_stats_counters_exclude_draft_from_published(): void
    {
        $this->seedCategory('stat-01', 'Опубликованная');
        $this->seedCategory('stat-02', 'Черновик');
        $this->seedCategory('stat-03', 'Пустая');

        // Published
        DB::table('kaspi_category_overrides')->insertOrIgnore([
            'category_id'    => 'stat-01',
            'seo_title'      => 'Title',
            'meta_description' => 'Desc',
            'h1'             => 'H1',
            'seo_text'       => 'Text',
            'seo_status'     => 'published',
            'has_blocking_warnings' => 0,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
        // Draft only (should NOT count as published)
        DB::table('kaspi_category_overrides')->insertOrIgnore([
            'category_id'       => 'stat-02',
            'draft_seo_title'   => 'Draft title',
            'seo_status'        => 'draft',
            'has_blocking_warnings' => 0,
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);
        // stat-03 has no override

        $published = DB::table('kaspi_category_overrides')
            ->where('seo_status', 'published')->count();
        $drafts = DB::table('kaspi_category_overrides')
            ->whereNotNull('draft_seo_title')->where('draft_seo_title', '!=', '')->count();

        $this->assertSame(1, $published, 'Only seo_status=published counts as published');
        $this->assertSame(1, $drafts, 'Draft-only record counted correctly');
    }

    public function test_stats_full_vs_partial_vs_none(): void
    {
        $this->seedCategory('cnt-01', 'Полное');
        $this->seedCategory('cnt-02', 'Частичное');
        $this->seedCategory('cnt-03', 'Пустое');

        // Full: all 4 fields
        DB::table('kaspi_category_overrides')->insertOrIgnore([
            'category_id'    => 'cnt-01',
            'seo_title'      => 'T', 'meta_description' => 'D', 'h1' => 'H', 'seo_text' => 'Txt',
            'seo_status'     => 'published', 'has_blocking_warnings' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // Partial: only seo_title
        DB::table('kaspi_category_overrides')->insertOrIgnore([
            'category_id'  => 'cnt-02',
            'seo_title'    => 'T only',
            'seo_status'   => 'published', 'has_blocking_warnings' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // cnt-03: no override

        $full = DB::table('kaspi_category_overrides')
            ->whereNotNull('seo_title')->where('seo_title', '!=', '')
            ->whereNotNull('meta_description')->where('meta_description', '!=', '')
            ->whereNotNull('h1')->where('h1', '!=', '')
            ->whereNotNull('seo_text')->where('seo_text', '!=', '')
            ->count();

        $hasSeoTitle = DB::table('kaspi_category_overrides')
            ->whereNotNull('seo_title')->where('seo_title', '!=', '')->count();

        $total = DB::table('kaspi_categories')->count();
        $none  = $total - $hasSeoTitle;

        $this->assertSame(1, $full);
        $this->assertSame(1, $none); // cnt-03 has no override
    }
}
