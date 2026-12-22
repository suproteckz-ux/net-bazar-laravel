<?php

namespace App\Services\Seo;

use App\Jobs\GenerateManualCategorySeoJob;
use App\Jobs\GenerateProductSeoJob;
use App\Models\AutopilotSetting;
use App\Models\PrimarySeodiscoveryRun;
use App\Models\SeoGenerationBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Discovers active products that need primary SEO and dispatches generation jobs.
 *
 * Independent of GSC data — works for any product that is public and indexable.
 * Respects the daily_primary_limit setting.
 * Uses cursor-based chunking to avoid loading the whole catalog into memory.
 */
class PrimarySeoPipelineService
{
    private AutopilotSetting $settings;

    public function __construct()
    {
        $this->settings = AutopilotSetting::current();
    }

    /**
     * Run one discovery cycle:
     * - Find products without SEO, with incomplete SEO, or with invalid SEO
     * - Respect daily_primary_limit
     * - Dispatch GenerateProductSeoJob for each candidate
     * - Return the discovery run record
     */
    public function runDiscovery(bool $isAuto = false): PrimarySeodiscoveryRun
    {
        return \Illuminate\Support\Facades\Cache::lock('seo-primary-discovery', 600)
            ->block(10, fn () => $this->lockedRunDiscovery($isAuto));
    }

    private function lockedRunDiscovery(bool $isAuto = false): PrimarySeodiscoveryRun
    {
        $run = PrimarySeodiscoveryRun::create([
            'type'       => 'catalog',
            'status'     => 'running',
            'started_at' => now(),
            'metadata'   => [
                'daily_limit' => $this->settings->daily_primary_limit,
                'batch_size'  => $this->settings->batch_size,
                'is_auto'     => $isAuto,
            ],
        ]);

        try {
            if ($this->settings->primary_seo_auto_publish) {
                $ready = \App\Models\ProductSeoOverride::query()->where('status','draft')->where('ai_generated',true)
                    ->where('has_blocking_warnings',false)
                    ->whereIn('sku', DB::table('products')->where('present',1)->whereNotNull('url_slug')->select('sku'))
                    ->whereNotIn('sku',DB::table('supplier_products')->where('indexable',false)->select('sku'));
                foreach ($ready->get() as $draft) {
                    if (!$draft->isComplete()) continue;
                    DB::transaction(function()use($draft){
                        $fresh=\App\Models\ProductSeoOverride::where('sku',$draft->sku)->lockForUpdate()->first();
                        if(!$fresh || !$fresh->ai_generated || $fresh->status!=='draft' || !$fresh->isComplete() || $fresh->has_blocking_warnings)return;
                        foreach(['seo_title','meta_description','h1'] as $key)if(SeoGenerationService::hasBrokenText($fresh->$key))return;
                        app(SeoGenerationService::class)->publishSku($fresh->sku,'autopilot',false);
                    });
                }
            }
            $remaining = $this->remainingSlotsToday();

            if ($remaining <= 0) {
                $run->markCompleted([
                    'found'      => 0,
                    'dispatched' => 0,
                    'skipped'    => 0,
                    'metadata'   => array_merge($run->metadata ?? [], [
                        'skip_reason' => 'Суточный лимит первичного SEO достигнут.',
                    ]),
                ]);
                return $run;
            }

            $dispatched = 0;
            $skipped    = 0;
            $found      = 0;
            $batchSize  = max(1, (int) ($this->settings->batch_size ?? 50));

            // Cursor-based iteration — never loads the full catalog into memory.
            // Uses an inner query for sku candidates and processes in $batchSize chunks.
            $query = DB::table('products as p')
                ->leftJoin('product_seo_overrides as pso', 'pso.sku', '=', 'p.sku')
                ->leftJoin('supplier_products as sp', 'sp.sku', '=', 'p.sku')
                ->where('p.present', 1)
                ->where(fn ($q) => $q->whereNull('sp.indexable')->orWhere('sp.indexable', true))
                ->whereNotNull('p.url_slug')
                ->where(function ($q) {
                    $q->whereNull('pso.sku')
                      ->orWhere(fn ($d) => $d->where('pso.status','draft')->where('pso.ai_generated',true)
                          ->where('pso.has_blocking_warnings',false)
                          ->where(fn ($missing) => $missing->whereNull('pso.seo_title')->orWhereNull('pso.h1')->orWhereNull('pso.meta_description')))
                      ->orWhere(function ($q2) {
                          $q2->where('pso.status', 'published')
                             ->where(fn ($q3) =>
                                 $q3->whereNull('pso.seo_title')->orWhere('pso.seo_title', '')
                                    ->orWhereNull('pso.meta_description')->orWhere('pso.meta_description', '')
                                    ->orWhereNull('pso.h1')->orWhere('pso.h1', '')
                             );
                      });
                })
                ->select('p.sku')
                ->orderBy('p.sku');

            // Count candidates before creating the batch so total_items reflects the
            // actual number of jobs dispatched, not the daily capacity ceiling.
            // Prevents batches from staying 'running' forever when candidates < limit
            // (BUG-02 / NB-SEO-08).
            $candidateCount   = (clone $query)->count();
            $actualToDispatch = min($candidateCount, $remaining);
            $batch            = $actualToDispatch > 0 ? $this->createBatch($actualToDispatch) : null;

            $cursor = '';
            while (true) {
                $rows = (clone $query)
                    ->where('p.sku', '>', $cursor)
                    ->limit($batchSize)
                    ->get();

                if ($rows->isEmpty()) break;

                foreach ($rows as $row) {
                    $found++;
                    if ($found > $remaining) {
                        $skipped++;
                        continue;
                    }
                    if (GenerateProductSeoJob::enqueue($row->sku, false, $batch?->id)) {
                        $dispatched++;
                    }
                }

                $cursor = $rows->last()->sku;

                if ($found >= $remaining) break;
            }

            $run->markCompleted([
                'found'      => $found,
                'dispatched' => $dispatched,
                'skipped'    => $skipped,
            ]);

            Log::info('Primary SEO discovery completed', [
                'found' => $found, 'dispatched' => $dispatched, 'batch_id' => $batch?->id,
            ]);

        } catch (\Throwable $e) {
            $run->markFailed($e->getMessage());
            Log::error('Primary SEO discovery failed', ['error' => $e->getMessage()]);
        }

        return $run;
    }

    /**
     * Detect products created/imported after the last discovery and enqueue them.
     * Used for the new-product pipeline (§5.2).
     */
    public function runNewProductDetection(): PrimarySeodiscoveryRun
    {
        return \Illuminate\Support\Facades\Cache::lock('seo-primary-discovery', 600)
            ->block(10, fn () => $this->lockedRunNewProductDetection());
    }

    private function lockedRunNewProductDetection(): PrimarySeodiscoveryRun
    {
        $run = PrimarySeodiscoveryRun::create([
            'type'       => 'new_products',
            'status'     => 'running',
            'started_at' => now(),
        ]);

        try {
            // Find products imported in the last 2 hours without any SEO override.
            // products table uses last_imported_at (no created_at column).
            $cutoff = now()->subHours(2);

            $skus = DB::table('products as p')
                ->leftJoin('product_seo_overrides as pso', 'pso.sku', '=', 'p.sku')
                ->leftJoin('supplier_products as sp', 'sp.sku', '=', 'p.sku')
                ->where('p.present', 1)
                ->where(fn ($q) => $q->whereNull('sp.indexable')->orWhere('sp.indexable', true))
                ->whereNotNull('p.url_slug')
                ->whereNull('pso.sku')               // no SEO override at all
                ->where('p.last_imported_at', '>=', $cutoff)
                ->pluck('p.sku')
                ->all();

            $found      = count($skus);
            $dispatched = 0;

            if (($limit = min($found, $this->remainingSlotsToday())) > 0) {
                $batch = $this->createBatch($limit);

                foreach (array_slice($skus, 0, $limit) as $sku) {
                    if (GenerateProductSeoJob::enqueue($sku, false, $batch->id)) {
                        $dispatched++;
                    }
                }
            }

            $run->markCompleted([
                'found'      => $found,
                'dispatched' => $dispatched,
                'skipped'    => max(0, $found - $dispatched),
            ]);

        } catch (\Throwable $e) {
            $run->markFailed($e->getMessage());
        }

        return $run;
    }

    /**
     * Discover active manual categories without published SEO and enqueue generation jobs.
     * Respects the same daily_primary_limit as product discovery.
     * Excludes empty categories (no products at all, including children).
     */
    public function runManualCategoryDiscovery(bool $isAuto = false, bool $manual = true): PrimarySeodiscoveryRun
    {
        return \Illuminate\Support\Facades\Cache::lock('seo-primary-discovery', 600)
            ->block(10, fn () => $this->lockedRunManualCategoryDiscovery($isAuto, $manual));
    }

    private function lockedRunManualCategoryDiscovery(bool $isAuto = false, bool $manual = true): PrimarySeodiscoveryRun
    {
        $run = PrimarySeodiscoveryRun::create([
            'type'       => $manual ? 'manual_categories' : 'kaspi_categories',
            'status'     => 'running',
            'started_at' => now(),
            'metadata'   => ['is_auto' => $isAuto],
        ]);

        try {
            if (!$manual && \Illuminate\Support\Facades\Artisan::call('netbazar:generate-category-slugs') !== 0) {
                throw new \RuntimeException('Не удалось обновить slug категорий');
            }
            $nonEmpty = CategoryScope::candidates($manual, app(SeoGenerationService::class));
            $remaining = $this->remainingSlotsToday();

            if ($remaining <= 0) {
                $run->markCompleted([
                    'found'      => 0,
                    'dispatched' => 0,
                    'skipped'    => 0,
                    'metadata'   => array_merge($run->metadata ?? [], [
                        'skip_reason' => 'Суточный лимит первичного SEO достигнут.',
                    ]),
                ]);
                return $run;
            }

            $found      = count($nonEmpty);
            $toDispatch = min($found, $remaining);
            $dispatched = 0;
            $skipped    = $found - $toDispatch;

            if ($toDispatch > 0) {
                $batch = SeoGenerationBatch::create([
                    'type'            => $manual ? 'manual_category_pipeline' : 'category',
                    'status'          => 'running',
                    'pilot_limit'     => null,       // no auto pilot limit; set via UI if needed
                    'total_items'     => $toDispatch, // actual jobs dispatched, not capacity
                    'success_count'   => 0,
                    'skipped_count'   => 0,
                    'error_count'     => 0,
                    'actual_cost_usd' => 0,
                    'started_by'      => 'autopilot',
                    'started_at'      => now(),
                ]);

                foreach (array_slice($nonEmpty, 0, $toDispatch) as $catId) {
                    if (($manual ? GenerateManualCategorySeoJob::class : \App\Jobs\GenerateCategorySeoJob::class)::enqueue($catId, false, $batch->id)) {
                        $dispatched++;
                    }
                }
            }

            $run->markCompleted(['found' => $found, 'dispatched' => $dispatched, 'skipped' => $skipped]);

            Log::info('Manual category SEO discovery completed', [
                'found' => $found, 'dispatched' => $dispatched,
            ]);

        } catch (\Throwable $e) {
            $run->markFailed($e->getMessage());
            Log::error('Manual category SEO discovery failed', ['error' => $e->getMessage()]);
        }

        return $run;
    }

    /**
     * How many primary SEO generation slots are left today.
     */
    private function remainingSlotsToday(): int
    {
        $limit = (int) ($this->settings->daily_primary_limit ?? 500);

        $dispatchedToday = PrimarySeodiscoveryRun::whereIn('type', ['catalog','manual_categories','kaspi_categories','new_products'])
            ->whereDate('started_at', today())
            ->whereIn('status', ['running', 'completed'])
            ->sum('dispatched');

        return max(0, $limit - (int) $dispatchedToday);
    }

    /**
     * Create a SeoGenerationBatch record for tracking this discovery cycle.
     * $totalItems must be the ACTUAL number of jobs dispatched, not the capacity.
     * pilot_limit is intentionally null here — it is a manual UI-only feature.
     */
    private function createBatch(int $totalItems): SeoGenerationBatch
    {
        return SeoGenerationBatch::create([
            'type'            => 'primary_pipeline',
            'status'          => 'running',
            'pilot_limit'     => null,
            'total_items'     => $totalItems,
            'success_count'   => 0,
            'skipped_count'   => 0,
            'error_count'     => 0,
            'actual_cost_usd' => 0,
            'started_by'      => 'autopilot',
            'started_at'      => now(),
        ]);
    }
}
