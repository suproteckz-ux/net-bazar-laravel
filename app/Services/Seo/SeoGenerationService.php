<?php

namespace App\Services\Seo;

use App\Exceptions\BudgetLimitException;
use App\Models\AiUsageLog;
use App\Models\ManualCategory;
use App\Models\ProductSeoOverride;
use App\Models\SeoAiSetting;
use App\Models\SeoGenerationBatch;
use App\Models\SeoPageSetting;
use App\Models\SeoRevision;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SeoGenerationService
{
    public function __construct(private SeoAiProvider $ai) {}

    /**
     * Generate and persist SEO for a single product SKU.
     * Does NOT auto-publish — sets status='draft'.
     *
     * @throws \RuntimeException if generation fails
     */
    public function generateForSku(string $sku, bool $overwritePublished = false, ?\Closure $cancelCheck = null): ProductSeoOverride
    {
        // Prevent concurrent generation for the same SKU (e.g., manual + queued job racing)
        $skuLock = Cache::lock('seo-sku-' . $sku, 60);
        if (!$skuLock->get()) {
            throw new \RuntimeException("Генерация SEO для {$sku} уже выполняется. Повторите позже.");
        }
        try {
            return $this->doGenerateForSku($sku, $overwritePublished, $cancelCheck);
        } finally {
            $skuLock->release();
        }
    }

    private function doGenerateForSku(string $sku, bool $overwritePublished, ?\Closure $cancelCheck = null): ProductSeoOverride
    {
        // Check cost limits before generating
        $this->checkCostLimits();

        $product = DB::table('products as p')
            ->leftJoin('kaspi_content as kc', 'kc.sku', '=', 'p.sku')
            ->leftJoin('supplier_products as sp','sp.sku','=','p.sku')
            ->where('p.sku', $sku)
            ->select(
                'p.sku', 'p.name', 'p.brand', 'p.editorial_description',
                DB::raw('COALESCE(sp.description,kc.description) as kaspi_description'),
                DB::raw('COALESCE(sp.attributes,kc.attributes_json) as attributes_json'),
            )
            ->first();

        if (!$product) {
            throw new \RuntimeException("Товар не найден: {$sku}");
        }

        $existing = ProductSeoOverride::find($sku);

        if ($existing && $existing->status === 'published' && !$existing->ai_generated && !$overwritePublished) {
            throw new \RuntimeException("SKU {$sku} имеет опубликованное SEO; передайте overwritePublished=true для перегенерации.");
        }

        // Build category context — deepest kaspi category by path length
        $categoryRow = DB::table('product_kaspi_categories as pkc')
            ->join('kaspi_categories as kc', 'kc.id', '=', 'pkc.category_id')
            ->where('pkc.sku', $sku)
            ->orderByRaw('LENGTH(kc.path) DESC')
            ->select('kc.id', 'kc.name', 'kc.path')
            ->first();

        // Prefer human-readable display name from category overrides if set
        $categoryDisplayName = null;
        if ($categoryRow?->id) {
            $categoryDisplayName = DB::table('kaspi_category_overrides')
                ->where('category_id', $categoryRow->id)
                ->value('display_name');
        }

        // Manual categories assigned to this product (site-side categorisation)
        $manualCategoryNames = DB::table('product_manual_categories as pmc')
            ->join('manual_categories as mc', 'mc.id', '=', 'pmc.manual_category_id')
            ->where('pmc.sku', $sku)
            ->where('mc.is_active', true)
            ->orderBy('pmc.sort_order')
            ->pluck('mc.name')
            ->toArray();

        // Build existing published SEO for context
        $existingSeo = null;
        if ($existing && $existing->status === 'published' && $existing->isPartial()) {
            $existingSeo = array_filter([
                'seo_title'        => $existing->seo_title,
                'meta_description' => $existing->meta_description,
                'h1'               => $existing->h1,
            ]);
        }

        $productData = [
            'name'                 => $product->name,
            'sku'                  => $product->sku,
            'brand'                => $product->brand,
            'category'             => $categoryDisplayName ?: ($categoryRow?->name ?? ''),
            'category_path'        => $categoryRow?->path ?? '',
            'manual_categories'    => $manualCategoryNames,
            'description'          => $product->kaspi_description,
            'editorial_description' => $product->editorial_description,
            'existing_seo'         => $existingSeo,
            'attributes'           => $this->parseAttributes($product->attributes_json),
        ];

        $result = $this->ai->generateProductSeo($productData, $cancelCheck);

        $warnings         = (array) ($result['warnings'] ?? []);
        $missingInfo      = (array) ($result['missing_information'] ?? []);
        $hasBlocking      = $this->classifyBlockingWarning($warnings);

        // Detect broken/concatenated text before saving (D15/NB-SEO-09).
        foreach (['seo_title', 'meta_description', 'h1', 'editorial_description'] as $field) {
            if (!empty($result[$field]) && self::hasBrokenText((string) $result[$field])) {
                $warnings[]  = "Поле {$field} содержит признаки склеенного текста и должно быть проверено вручную.";
                $hasBlocking = true;
                Log::warning("SEO generation: broken text detected in {$field} for {$sku}");
            }
        }

        $override = ProductSeoOverride::updateOrCreate(
            ['sku' => $sku],
            [
                'seo_title'                   => $result['seo_title'],
                'meta_description'            => $result['meta_description'],
                'h1'                          => $result['h1'],
                'draft_editorial_description' => $result['editorial_description'] ?? null,
                'status'                      => 'draft',
                'ai_generated'                => true,
                'ai_model'                    => $this->resolvedModel(),
                'generated_at'                => now(),
                'ai_warnings'                 => !empty($warnings) ? $warnings : null,
                'ai_missing_info'             => !empty($missingInfo) ? $missingInfo : null,
                'has_blocking_warnings'       => $hasBlocking,
            ]
        );

        // Record revision for each changed SEO field
        foreach (['seo_title', 'meta_description', 'h1'] as $field) {
            SeoRevision::record(
                entityType: 'product',
                entityId:   $sku,
                field:      $field,
                oldValue:   $existing?->$field,
                newValue:   $override->$field,
                source:     'ai',
                aiModel:    $this->resolvedModel(),
                status:     'draft',
            );
        }

        if ($hasBlocking) {
            Log::warning("SEO generation: blocking warnings for {$sku}", $warnings);
        } elseif (!empty($warnings)) {
            Log::info("SEO generation warnings for {$sku}", $warnings);
        }

        // Auto-publish when enabled in settings and no blocking warnings
        if (!$hasBlocking && $this->autoPublishEnabled()) {
            try {
                $this->publishSku($sku, 'auto');
            } catch (\Throwable $e) {
                Log::warning("Auto-publish failed for {$sku}", ['error' => $e->getMessage()]);
                // Non-fatal: SEO was generated, auto-publish is best-effort
            }
        }

        return $override->fresh();
    }

    // Phrases that indicate a factual contradiction — block mass publish until manually reviewed
    private function classifyBlockingWarning(array $warnings): bool
    {
        $patterns = [
            'противоречие', 'противоречит', 'не совпадает', 'несоответствие',
            'конфликт', 'ошибка в данных', 'неверные данные',
        ];
        foreach ($warnings as $warning) {
            $lower = mb_strtolower((string) $warning);
            foreach ($patterns as $pattern) {
                if (str_contains($lower, $pattern)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Detect concatenated/broken text from adjacent-string splice errors.
     * Returns true when the text should be rejected as malformed (D15/NB-SEO-09).
     * Checks: CamelCase in Cyrillic (е.g. "купиКупить"), broken punctuation, truncation.
     */
    public static function hasBrokenText(string $text): bool
    {
        if (mb_strlen($text) < 5) return false;
        // Cyrillic lowercase immediately followed by uppercase (adjacent splice)
        if (preg_match('/[а-яё][А-ЯЁ]/u', $text)) return true;
        // Latin lowercase followed by uppercase inside a word (also indicates splicing)
        if (preg_match('/[a-z][A-Z](?=[a-z])/', $text)) return true;
        // Mid-word punctuation glitches like "онлайн.ть" or "NetBazar.ть"
        if (preg_match('/[a-zA-Zа-яёА-ЯЁ]\.[а-яё]/u', $text)) return true;
        return false;
    }

    /**
     * Generate and persist SEO for a Kaspi category.
     * Updates kaspi_category_overrides with draft SEO content.
     *
     * @throws \RuntimeException if category not found or generation fails
     */
    public function generateForCategory(string $categoryId, bool $overwritePublished = false, ?\Closure $cancelCheck = null): array
    {
        $this->checkCostLimits();

        $category = DB::table('kaspi_categories as kc')
            ->leftJoin('kaspi_category_overrides as kco', 'kco.category_id', '=', 'kc.id')
            ->where('kc.id', $categoryId)
            ->select('kc.id', 'kc.name', 'kc.path', 'kco.display_name', 'kco.seo_status', 'kco.seo_title')
            ->first();

        if (!$category) {
            throw new \RuntimeException("Категория не найдена: {$categoryId}");
        }

        $productCount = DB::table('product_kaspi_categories')
            ->where('category_id', $categoryId)
            ->count();

        // 8 representative in-stock product names for richer AI context
        $sampleProducts = DB::table('products as p')
            ->join('product_kaspi_categories as pkc', 'pkc.sku', '=', 'p.sku')
            ->where('pkc.category_id', $categoryId)
            ->where('p.present', 1)
            ->orderBy('p.price_kzt', 'asc')
            ->limit(8)
            ->pluck('p.name')
            ->toArray();

        // Top brands in this category
        $topBrands = DB::table('products as p')
            ->join('product_kaspi_categories as pkc', 'pkc.sku', '=', 'p.sku')
            ->where('pkc.category_id', $categoryId)
            ->where('p.present', 1)
            ->whereNotNull('p.brand')
            ->where('p.brand', '!=', '')
            ->where('p.brand', '!=', 'No brand')
            ->groupBy('p.brand')
            ->orderByRaw('COUNT(*) DESC')
            ->limit(8)
            ->pluck('p.brand')
            ->toArray();

        // Price range (KZT) for present products
        $priceStats = DB::table('products as p')
            ->join('product_kaspi_categories as pkc', 'pkc.sku', '=', 'p.sku')
            ->where('pkc.category_id', $categoryId)
            ->where('p.present', 1)
            ->where('p.price_kzt', '>', 0)
            ->selectRaw('MIN(p.price_kzt) as min_price, MAX(p.price_kzt) as max_price')
            ->first();

        // Direct subcategory names (immediate children only — not full tree)
        $subcategories = DB::table('kaspi_categories as kc')
            ->leftJoin('kaspi_category_overrides as kco', 'kco.category_id', '=', 'kc.id')
            ->where('kc.parent_id', $categoryId)
            ->orderBy('kc.name')
            ->limit(10)
            ->pluck('kc.name')
            ->toArray();

        $categoryData = [
            'id'              => $categoryId,
            'name'            => $category->display_name ?: $category->name,
            'path'            => $category->path,
            'product_count'   => $productCount,
            'sample_products' => $sampleProducts,
            'top_brands'      => $topBrands,
            'price_min_kzt'   => $priceStats?->min_price ? (int) $priceStats->min_price : null,
            'price_max_kzt'   => $priceStats?->max_price ? (int) $priceStats->max_price : null,
            'subcategories'   => $subcategories,
        ];

        $result = $this->ai->generateCategorySeo($categoryData, $cancelCheck);

        $warnings    = (array) ($result['warnings'] ?? []);
        $missingInfo = (array) ($result['missing_information'] ?? []);
        $hasBlocking = $this->classifyBlockingWarning($warnings);

        // Save to DRAFT columns — live SEO (seo_title, meta_description, h1, seo_text) is not
        // touched until the owner explicitly publishes the draft via publishCategoryDraft().
        DB::table('kaspi_category_overrides')->updateOrInsert(
            ['category_id' => $categoryId],
            [
                'draft_seo_title'        => $result['seo_title'],
                'draft_meta_description' => $result['meta_description'],
                'draft_h1'               => $result['h1'],
                'draft_seo_text'         => $result['editorial_description'],
                'seo_ai_generated'       => true,
                'seo_status'             => 'draft',
                'ai_warnings'            => !empty($warnings) ? json_encode($warnings) : null,
                'ai_missing_info'        => !empty($missingInfo) ? json_encode($missingInfo) : null,
                'has_blocking_warnings'  => $hasBlocking,
                'updated_at'             => now(),
            ]
        );

        if ($hasBlocking) {
            Log::warning("SEO category generation: blocking warnings for category {$categoryId}", $warnings);
        } elseif (!empty($warnings)) {
            Log::info("SEO category generation warnings for category {$categoryId}", $warnings);
        }

        // Auto-publish when enabled in settings and no blocking warnings
        if (!$hasBlocking && $this->autoPublishCategoriesEnabled()) {
            try {
                $this->publishCategoryDraft($categoryId);
            } catch (\Throwable $e) {
                Log::warning("Auto-publish category failed for {$categoryId}", ['error' => $e->getMessage()]);
            }
        }

        return $result;
    }

    /**
     * Generate and persist SEO for a manual category.
     * Writes to draft columns — live fields are not updated until publishManualCategoryDraft().
     *
     * Field mapping (manual_categories ↔ AI output):
     *   seo_description ← draft_meta_description ← meta_description
     *   description     ← draft_seo_text          ← editorial_description
     *
     * @throws \RuntimeException
     */
    public function generateForManualCategory(int $categoryId, bool $overwritePublished = false, ?\Closure $cancelCheck = null): ManualCategory
    {
        $this->checkCostLimits();

        $category = DB::table('manual_categories as mc')
            ->leftJoin('manual_categories as parent', 'parent.id', '=', 'mc.parent_id')
            ->where('mc.id', $categoryId)
            ->select('mc.*', DB::raw('parent.name as parent_name'))
            ->first();

        if (!$category) {
            throw new \RuntimeException("Ручная категория не найдена: {$categoryId}");
        }

        if (!$overwritePublished
            && ($category->seo_status ?? 'none') === 'published'
            && !empty($category->seo_title)
            && !empty($category->seo_description)
            && !empty($category->h1)
        ) {
            Log::info("Skipping manual category {$categoryId}: fully published SEO already exists.");
            return ManualCategory::findOrFail($categoryId);
        }

        // If a non-blocking draft already exists, publish it instead of calling AI again.
        // This avoids wasting quota when autopilot re-discovers a category that already has
        // a ready draft but was not auto-published (e.g. auto_publish was off at generation time).
        if (!$overwritePublished
            && !empty($category->draft_seo_title)
            && !$category->has_blocking_warnings
        ) {
            Log::info("Manual category {$categoryId}: publishing existing draft without AI call.");
            if ($this->autoPublishCategoriesEnabled()) {
                $this->publishManualCategoryDraft($categoryId);
            }
            return ManualCategory::findOrFail($categoryId);
        }

        // Product IDs for this category and active children
        $childIds = DB::table('manual_categories')
            ->where('parent_id', $categoryId)
            ->where('is_active', true)
            ->pluck('id')
            ->toArray();
        $allIds = array_merge([$categoryId], $childIds);

        $productCount = DB::table('product_manual_categories')
            ->whereIn('manual_category_id', $allIds)
            ->count();

        $sampleProducts = DB::table('products as p')
            ->join('product_manual_categories as pmc', 'pmc.sku', '=', 'p.sku')
            ->whereIn('pmc.manual_category_id', $allIds)
            ->where('p.present', 1)
            ->orderBy('p.price_kzt', 'asc')
            ->limit(8)
            ->pluck('p.name')
            ->toArray();

        $topBrands = DB::table('products as p')
            ->join('product_manual_categories as pmc', 'pmc.sku', '=', 'p.sku')
            ->whereIn('pmc.manual_category_id', $allIds)
            ->where('p.present', 1)
            ->whereNotNull('p.brand')->where('p.brand', '!=', '')->where('p.brand', '!=', 'No brand')
            ->groupBy('p.brand')
            ->orderByRaw('COUNT(*) DESC')
            ->limit(8)
            ->pluck('p.brand')
            ->toArray();

        $priceStats = DB::table('products as p')
            ->join('product_manual_categories as pmc', 'pmc.sku', '=', 'p.sku')
            ->whereIn('pmc.manual_category_id', $allIds)
            ->where('p.present', 1)
            ->where('p.price_kzt', '>', 0)
            ->selectRaw('MIN(p.price_kzt) as min_price, MAX(p.price_kzt) as max_price')
            ->first();

        $subcategoryNames = DB::table('manual_categories')
            ->where('parent_id', $categoryId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->limit(10)
            ->pluck('name')
            ->toArray();

        $path = $category->parent_name
            ? $category->parent_name . ' > ' . $category->name
            : $category->name;

        $categoryData = [
            'id'              => 'mc-' . $categoryId,
            'name'            => $category->name,
            'path'            => $path,
            'product_count'   => $productCount,
            'sample_products' => $sampleProducts,
            'top_brands'      => $topBrands,
            'price_min_kzt'   => $priceStats?->min_price ? (int) $priceStats->min_price : null,
            'price_max_kzt'   => $priceStats?->max_price ? (int) $priceStats->max_price : null,
            'subcategories'   => $subcategoryNames,
        ];

        $result = $this->ai->generateCategorySeo($categoryData, $cancelCheck);

        $warnings    = (array) ($result['warnings'] ?? []);
        $missingInfo = (array) ($result['missing_information'] ?? []);
        $hasBlocking = $this->classifyBlockingWarning($warnings);

        // Detect broken/concatenated text before saving (D15/NB-SEO-09).
        foreach (['seo_title', 'meta_description', 'h1', 'editorial_description'] as $field) {
            if (!empty($result[$field]) && self::hasBrokenText((string) $result[$field])) {
                $warnings[]  = "Поле {$field} содержит признаки склеенного текста и должно быть проверено вручную.";
                $hasBlocking = true;
                Log::warning("SEO manual category: broken text in {$field} for category {$categoryId}");
            }
        }

        DB::table('manual_categories')->where('id', $categoryId)->update([
            'draft_seo_title'        => $result['seo_title'],
            'draft_meta_description' => $result['meta_description'],
            'draft_h1'               => $result['h1'],
            'draft_seo_text'         => $result['editorial_description'] ?? null,
            'seo_ai_generated'       => true,
            'seo_status'             => 'draft',
            'ai_warnings'            => !empty($warnings) ? json_encode($warnings) : null,
            'ai_missing_info'        => !empty($missingInfo) ? json_encode($missingInfo) : null,
            'has_blocking_warnings'  => $hasBlocking,
            'updated_at'             => now(),
        ]);

        if ($hasBlocking) {
            Log::warning("SEO manual category: blocking warnings for {$categoryId}", $warnings);
        }

        if (!$hasBlocking && $this->autoPublishCategoriesEnabled()) {
            try {
                $this->publishManualCategoryDraft($categoryId);
            } catch (\Throwable $e) {
                Log::warning("Auto-publish manual category failed for {$categoryId}", ['error' => $e->getMessage()]);
            }
        }

        return ManualCategory::findOrFail($categoryId)->fresh();
    }

    /**
     * Publish AI draft SEO for a manual category.
     * Copies draft columns → live columns, then clears draft columns.
     *
     *   draft_seo_title        → seo_title
     *   draft_meta_description → seo_description
     *   draft_h1               → h1
     *   draft_seo_text         → description
     */
    public function publishManualCategoryDraft(int $categoryId): void
    {
        $cat = DB::table('manual_categories')->where('id', $categoryId)->first();

        if (!$cat || empty($cat->draft_seo_title)) {
            throw new \RuntimeException("Нет AI-черновика для ручной категории {$categoryId}");
        }

        DB::table('manual_categories')->where('id', $categoryId)->update([
            'seo_title'              => $cat->draft_seo_title,
            'seo_description'        => $cat->draft_meta_description,
            'h1'                     => $cat->draft_h1,
            'description'            => $cat->draft_seo_text,
            'draft_seo_title'        => null,
            'draft_meta_description' => null,
            'draft_h1'               => null,
            'draft_seo_text'         => null,
            'seo_status'             => 'published',
            'updated_at'             => now(),
        ]);
    }

    /**
     * Generate and persist SEO for a static page (home, catalog, about, contacts, delivery).
     * Updates seo_page_settings directly — no draft/publish workflow for pages.
     *
     * @throws \RuntimeException if page not found or generation fails
     */
    public function generateForPage(string $pageKey): array
    {
        $this->checkCostLimits();

        $page = SeoPageSetting::find($pageKey);
        if (!$page) {
            throw new \RuntimeException("Страница не найдена: {$pageKey}");
        }

        $pageNames = [
            'home'     => 'Главная страница интернет-магазина NetBazar',
            'catalog'  => 'Каталог товаров NetBazar',
            'about'    => 'О компании NetBazar (Алматы, Казахстан)',
            'contacts' => 'Контакты NetBazar (Алматы, Казахстан)',
            'delivery' => 'Доставка и оплата NetBazar',
        ];

        // For home/catalog: pass actual top product categories so the AI describes
        // real assortment. Never pass product count — it changes constantly.
        $topCategories = [];
        if (in_array($pageKey, ['home', 'catalog'])) {
            $topCategories = DB::table('product_kaspi_categories as pkc')
                ->join('kaspi_categories as kc', 'kc.id', '=', 'pkc.category_id')
                ->join('products as p', 'p.sku', '=', 'pkc.sku')
                ->where('p.present', 1)
                ->groupBy('kc.id', 'kc.name')
                ->orderByRaw('COUNT(*) DESC')
                ->limit(10)
                ->pluck('kc.name')
                ->toArray();
        }

        $pageData = [
            'id'              => 'page-' . $pageKey,
            'name'            => $pageNames[$pageKey] ?? $pageKey,
            'path'            => $pageNames[$pageKey] ?? $pageKey,
            'product_count'   => null,
            'sample_products' => $topCategories,
        ];

        $result = $this->ai->generateCategorySeo($pageData);

        // Save to DRAFT columns — live SEO is not touched until owner publishes via publishPageDraft()
        $page->update([
            'draft_seo_title'        => $result['seo_title'],
            'draft_meta_description' => $result['meta_description'],
            'draft_h1'               => $result['h1'],
            'draft_intro_text'       => $result['editorial_description'] ?? null,
        ]);

        if (!empty($result['warnings'])) {
            Log::info("SEO page generation warnings for page {$pageKey}", $result['warnings']);
        }

        return $result;
    }

    /**
     * Copy AI draft SEO to live fields for a Kaspi category.
     * This is the only path that makes AI-generated category SEO public.
     */
    public function publishCategoryDraft(string $categoryId): void
    {
        $override = DB::table('kaspi_category_overrides')->where('category_id', $categoryId)->first();
        if (!$override || empty($override->draft_seo_title)) {
            throw new \RuntimeException("Нет AI-черновика для категории {$categoryId}");
        }

        DB::table('kaspi_category_overrides')
            ->where('category_id', $categoryId)
            ->update([
                'seo_title'              => $override->draft_seo_title,
                'meta_description'       => $override->draft_meta_description,
                'h1'                     => $override->draft_h1,
                'seo_text'               => $override->draft_seo_text,
                'draft_seo_title'        => null,
                'draft_meta_description' => null,
                'draft_h1'               => null,
                'draft_seo_text'         => null,
                'seo_status'             => 'published',
                'updated_at'             => now(),
            ]);
    }

    /**
     * Copy AI draft SEO to live fields for a static page.
     */
    public function publishPageDraft(string $pageKey): void
    {
        $page = SeoPageSetting::find($pageKey);
        if (!$page || empty($page->draft_seo_title)) {
            throw new \RuntimeException("Нет AI-черновика для страницы {$pageKey}");
        }

        $page->update([
            'seo_title'              => $page->draft_seo_title,
            'meta_description'       => $page->draft_meta_description,
            'h1'                     => $page->draft_h1,
            'intro_text'             => $page->draft_intro_text,
            'draft_seo_title'        => null,
            'draft_meta_description' => null,
            'draft_h1'               => null,
            'draft_intro_text'       => null,
        ]);
    }

    /**
     * Generate SEO for a batch of SKUs.
     * Returns ['success' => [...], 'failed' => [sku => error_message, ...]]
     */
    public function generateBatch(array $skus, bool $overwritePublished = false): array
    {
        $success = [];
        $failed  = [];

        foreach ($skus as $sku) {
            try {
                $this->checkCostLimits();
            } catch (\RuntimeException $e) {
                // Cost limit reached — stop batch
                foreach (array_slice($skus, array_search($sku, $skus)) as $remaining) {
                    $failed[$remaining] = $e->getMessage();
                }
                break;
            }

            try {
                $success[] = $sku;
                $this->generateForSku($sku, $overwritePublished);
            } catch (\Throwable $e) {
                array_pop($success);
                $failed[$sku] = $e->getMessage();
                Log::warning("SEO batch: failed for {$sku}", ['error' => $e->getMessage()]);
            }
        }

        return ['success' => $success, 'failed' => $failed];
    }

    /**
     * Publish a draft SEO override.
     * - Updates product_seo_overrides.status to 'published'
     * - Optionally copies editorial_description to products table (atomic)
     */
    public function publishSku(string $sku, ?string $approvedBy = null): ProductSeoOverride
    {
        $override = ProductSeoOverride::findOrFail($sku);

        if (!$override->isPartial()) {
            throw new \RuntimeException('SEO данные пусты — нельзя публиковать пустой черновик.');
        }

        DB::transaction(function () use ($override, $sku, $approvedBy) {
            $previousStatus = $override->status;

            $override->update([
                'status'      => 'published',
                'approved_by' => $approvedBy ?? auth()->user()?->email,
                'approved_at' => now(),
            ]);

            // Record each field value at publication time — these snapshots enable rollback
            foreach (['seo_title', 'meta_description', 'h1'] as $field) {
                if (!empty($override->$field)) {
                    SeoRevision::record(
                        entityType: 'product',
                        entityId:   $sku,
                        field:      $field,
                        oldValue:   null,
                        newValue:   $override->$field,
                        source:     'publish',
                        changedBy:  $approvedBy ?? auth()->user()?->email,
                        status:     'published',
                    );
                }
            }

            SeoRevision::record(
                entityType: 'product',
                entityId:   $sku,
                field:      'status',
                oldValue:   $previousStatus,
                newValue:   'published',
                source:     'manual',
                changedBy:  $approvedBy ?? auth()->user()?->email,
                status:     'published',
            );

            // Copy AI editorial description to products table when publishing
            if (!empty($override->draft_editorial_description)) {
                DB::table('products')
                    ->where('sku', $sku)
                    ->update(['editorial_description' => $override->draft_editorial_description]);
            }
        });

        // Invalidate sitemap caches so the newly published product's lastmod
        // appears in the sitemap on the next request without waiting 24 h.
        \App\Http\Controllers\SitemapController::forgetProductCache();

        return $override->fresh();
    }

    private function autoPublishEnabled(): bool
    {
        try {
            // When the primary SEO pipeline is active, autopilot_settings.primary_seo_auto_publish
            // takes precedence — it allows the admin to control auto-publish independently of the
            // general AI settings toggle (D08/NB-SEO-09).
            $autopilot = \App\Models\AutopilotSetting::current();
            if ($autopilot->primary_seo_enabled) {
                return (bool) $autopilot->primary_seo_auto_publish;
            }
            return (bool) SeoAiSetting::current()->auto_publish_on_success;
        } catch (\Throwable) {
            return false;
        }
    }

    private function autoPublishCategoriesEnabled(): bool
    {
        try {
            return (bool) SeoAiSetting::current()->auto_publish_categories_on_success;
        } catch (\Throwable) {
            return false;
        }
    }

    private function checkCostLimits(): void
    {
        // Serialise budget reads so parallel queue workers can't both pass the same threshold.
        // The lock is held only for the DB read (< 100 ms), not during the OpenAI call.
        // Residual over-spend risk: at most one additional request worth of cost if two workers
        // pass the check before either records usage.  Production queue runs 1 worker by default.
        $lock    = Cache::lock('seo-budget-check', 10);
        $acquired = $lock->get();

        try {
            $s = SeoAiSetting::current();

            if ((float) $s->daily_limit_usd > 0) {
                $todayCost = AiUsageLog::todayCostUsd();
                if ($todayCost >= (float) $s->daily_limit_usd) {
                    throw new BudgetLimitException(
                        "Дневной лимит расходов \${$s->daily_limit_usd} достигнут (потрачено \$" . number_format($todayCost, 4) . ').'
                    );
                }
            }

            if ((float) $s->monthly_limit_usd > 0) {
                $monthCost = AiUsageLog::monthCostUsd();
                if ($monthCost >= (float) $s->monthly_limit_usd) {
                    throw new BudgetLimitException(
                        "Месячный лимит расходов \${$s->monthly_limit_usd} достигнут."
                    );
                }
            }
        } catch (BudgetLimitException $e) {
            throw $e;
        } catch (\Throwable) {
            // If limit check fails (table doesn't exist yet), allow generation
        } finally {
            if ($acquired) {
                $lock->release();
            }
        }
    }

    private function resolvedModel(): string
    {
        try {
            return SeoAiSetting::current()->model;
        } catch (\Throwable) {
            return config('seo.ai.model', 'gpt-4o-mini');
        }
    }

    private function parseAttributes(?string $json): array
    {
        if (empty($json) || $json === '[]' || $json === '{}') {
            return [];
        }
        $data = json_decode($json, true);
        return is_array($data) ? $data : [];
    }
}
