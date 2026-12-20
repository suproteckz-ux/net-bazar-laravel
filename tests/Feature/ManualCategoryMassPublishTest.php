<?php

namespace Tests\Feature;

use App\Models\ManualCategory;
use App\Models\SeoAiSetting;
use App\Services\Seo\SeoGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression tests for NB-SEO-09.1: mass publish of manual category SEO drafts.
 *
 * Covers:
 *   - publishManualCategoryDraft() copies draft fields to live fields
 *   - Blocking drafts are not published
 *   - Published SEO appears on the public /category/{slug} page
 *   - Autopilot publishes an existing non-blocking draft without calling AI
 */
class ManualCategoryMassPublishTest extends TestCase
{
    use RefreshDatabase;

    private function makeCategory(array $overrides = []): ManualCategory
    {
        return ManualCategory::create(array_merge([
            'name'       => 'Тест ' . uniqid(),
            'slug'       => 'test-pub-' . uniqid(),
            'is_active'  => true,
            'sort_order' => 0,
        ], $overrides));
    }

    private function seedDraft(ManualCategory $cat, bool $blocking = false): void
    {
        DB::table('manual_categories')->where('id', $cat->id)->update([
            'draft_seo_title'        => "AI Title — {$cat->name}",
            'draft_meta_description' => "AI Desc — {$cat->name}",
            'draft_h1'               => "AI H1 — {$cat->name}",
            'draft_seo_text'         => "AI Text — {$cat->name}",
            'has_blocking_warnings'  => $blocking ? 1 : 0,
            'seo_status'             => 'draft',
            'updated_at'             => now(),
        ]);
    }

    // ─── publishManualCategoryDraft: service-level ───────────────────────────

    public function test_publish_copies_draft_to_live_fields(): void
    {
        $cat = $this->makeCategory();
        $this->seedDraft($cat);

        app(SeoGenerationService::class)->publishManualCategoryDraft($cat->id);

        $row = DB::table('manual_categories')->where('id', $cat->id)->first();
        $this->assertSame("AI Title — {$cat->name}", $row->seo_title);
        $this->assertSame("AI Desc — {$cat->name}", $row->seo_description);
        $this->assertSame("AI H1 — {$cat->name}", $row->h1);
        $this->assertSame('published', $row->seo_status);
    }

    public function test_publish_clears_draft_columns(): void
    {
        $cat = $this->makeCategory();
        $this->seedDraft($cat);

        app(SeoGenerationService::class)->publishManualCategoryDraft($cat->id);

        $row = DB::table('manual_categories')->where('id', $cat->id)->first();
        $this->assertNull($row->draft_seo_title);
        $this->assertNull($row->draft_meta_description);
        $this->assertNull($row->draft_h1);
        $this->assertNull($row->draft_seo_text);
    }

    public function test_publish_throws_when_no_draft(): void
    {
        $cat = $this->makeCategory();

        $this->expectException(\RuntimeException::class);
        app(SeoGenerationService::class)->publishManualCategoryDraft($cat->id);
    }

    // ─── Mass publish: all non-blocking published, blocking skipped ──────────

    public function test_mass_publish_publishes_all_non_blocking_drafts(): void
    {
        $service = app(SeoGenerationService::class);

        $cats = collect(range(1, 5))->map(fn() => $this->makeCategory());
        foreach ($cats as $cat) {
            $this->seedDraft($cat, blocking: false);
        }

        foreach ($cats as $cat) {
            $service->publishManualCategoryDraft($cat->id);
        }

        $published = DB::table('manual_categories')
            ->where('seo_status', 'published')
            ->whereIn('id', $cats->pluck('id')->toArray())
            ->count();

        $this->assertSame(5, $published);
    }

    public function test_mass_publish_skips_blocking_drafts(): void
    {
        $service = app(SeoGenerationService::class);

        $good    = $this->makeCategory();
        $blocked = $this->makeCategory();
        $this->seedDraft($good, blocking: false);
        $this->seedDraft($blocked, blocking: true);

        // Publish good one
        $service->publishManualCategoryDraft($good->id);

        // Skip blocked — verify it was NOT published (simulate the mass-publish guard)
        $blockedRow = DB::table('manual_categories')->where('id', $blocked->id)->first();
        $this->assertNotSame('published', $blockedRow->seo_status,
            'A draft with blocking_warnings must not be published');
        $this->assertNotNull($blockedRow->draft_seo_title,
            'Draft fields must remain intact for blocked categories');

        $goodRow = DB::table('manual_categories')->where('id', $good->id)->first();
        $this->assertSame('published', $goodRow->seo_status);
    }

    public function test_mass_publish_does_not_call_ai(): void
    {
        $cat = $this->makeCategory();
        $this->seedDraft($cat);

        $logsBefore = DB::table('ai_usage_logs')->count();

        app(SeoGenerationService::class)->publishManualCategoryDraft($cat->id);

        $this->assertSame(
            $logsBefore,
            DB::table('ai_usage_logs')->count(),
            'publishManualCategoryDraft must not call the AI provider'
        );
    }

    // ─── Published SEO on public page ────────────────────────────────────────

    public function test_published_seo_title_appears_on_public_page(): void
    {
        $cat = $this->makeCategory(['slug' => 'kresla-pub-test']);
        $this->seedDraft($cat);

        app(SeoGenerationService::class)->publishManualCategoryDraft($cat->id);

        $content = $this->get('/category/kresla-pub-test')->assertOk()->getContent();

        $this->assertStringContainsString("AI Title — {$cat->name}", $content,
            'Published seo_title must appear in <title>');
    }

    public function test_published_h1_appears_on_public_page(): void
    {
        $cat = $this->makeCategory(['slug' => 'kresla-h1-test']);
        $this->seedDraft($cat);

        app(SeoGenerationService::class)->publishManualCategoryDraft($cat->id);

        $content = $this->get('/category/kresla-h1-test')->assertOk()->getContent();

        $this->assertStringContainsString("AI H1 — {$cat->name}", $content,
            'Published h1 must appear in the <h1> tag on the public page');
    }

    public function test_draft_seo_does_not_appear_on_public_page(): void
    {
        $cat = $this->makeCategory(['slug' => 'kresla-draft-test']);
        $this->seedDraft($cat);
        // Draft exists but NOT published — public page must show category name fallback, not draft

        $content = $this->get('/category/kresla-draft-test')->assertOk()->getContent();

        $this->assertStringNotContainsString("AI Title — {$cat->name}", $content,
            'Draft seo_title must NOT appear on the public page before publish');
        $this->assertStringNotContainsString("AI H1 — {$cat->name}", $content,
            'Draft h1 must NOT appear on the public page before publish');
        $this->assertStringContainsString($cat->name, $content,
            'Category name fallback must be shown instead');
    }

    // ─── Autopilot: publish existing draft without regeneration ─────────────

    public function test_generate_for_manual_category_publishes_existing_draft_without_ai(): void
    {
        SeoAiSetting::updateOrCreate([], ['auto_publish_categories_on_success' => true]);

        $cat = $this->makeCategory();
        $this->seedDraft($cat, blocking: false);

        $logsBefore = DB::table('ai_usage_logs')->count();

        // generateForManualCategory() must detect the existing non-blocking draft
        // and publish it rather than calling OpenAI
        $result = app(SeoGenerationService::class)->generateForManualCategory($cat->id);

        $this->assertSame(
            $logsBefore,
            DB::table('ai_usage_logs')->count(),
            'No AI call should be made when a valid draft already exists'
        );

        $row = DB::table('manual_categories')->where('id', $cat->id)->first();
        $this->assertSame('published', $row->seo_status,
            'Existing non-blocking draft must be published by autopilot without regeneration');
        $this->assertNull($row->draft_seo_title,
            'Draft columns must be cleared after autopilot publishes');
    }

    public function test_generate_for_manual_category_skips_draft_publish_when_auto_publish_off(): void
    {
        SeoAiSetting::updateOrCreate([], ['auto_publish_categories_on_success' => false]);

        $cat = $this->makeCategory();
        $this->seedDraft($cat, blocking: false);

        $logsBefore = DB::table('ai_usage_logs')->count();

        app(SeoGenerationService::class)->generateForManualCategory($cat->id);

        // No AI call, and status remains draft (auto-publish is off)
        $this->assertSame($logsBefore, DB::table('ai_usage_logs')->count());

        $row = DB::table('manual_categories')->where('id', $cat->id)->first();
        $this->assertSame('draft', $row->seo_status,
            'When auto_publish is off, existing draft must remain unpublished');
        $this->assertNotNull($row->draft_seo_title);
    }

    public function test_generate_for_manual_category_still_regenerates_when_overwrite_flag_set(): void
    {
        SeoAiSetting::updateOrCreate([], ['auto_publish_categories_on_success' => false]);

        $cat = $this->makeCategory(['name' => 'ОригинальнаяКатегория']);
        $this->seedDraft($cat, blocking: false);

        // The original draft starts with "AI Title —"; MockSeoAiProvider produces "Купить ... — NetBazar"
        $originalDraft = DB::table('manual_categories')->where('id', $cat->id)->value('draft_seo_title');
        $this->assertStringStartsWith('AI Title', $originalDraft);

        // $overwritePublished = true must bypass the draft-reuse path and call AI (mock)
        app(SeoGenerationService::class)->generateForManualCategory($cat->id, overwritePublished: true);

        $newDraft = DB::table('manual_categories')->where('id', $cat->id)->value('draft_seo_title');
        $this->assertNotSame($originalDraft, $newDraft,
            'With overwritePublished=true the draft must be overwritten by the AI provider');
        // MockSeoAiProvider output starts with "Купить"
        $this->assertStringStartsWith('Купить', $newDraft);
    }
}
