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
                      ->orWhere('pso.status', 'draft')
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
                    if ($dispatched >= $remaining) {
                        $skipped++;
                        continue;
                    }
                    GenerateProductSeoJob::dispatch($row->sku, false, $batch?->id)
                        ->onQueue('default');
                    $dispatched++;
                }

                $cursor = $rows->last()->sku;

                if ($dispatched >= $remaining) break;
            }

            $run->markCompleted([
                'found'      => $found,
                'dispatched' => $dispatched,
                'skipped'    => $skipped,
            ]);

            Log::info('Primary SEO discovery completed', [
                'found' => $found, 'dispatched' => $dispatched, 'batch_id' => $batch->id,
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

            if ($found > 0) {
                $limit = min($found, (int) ($this->settings->daily_primary_limit ?? 500));
                $batch = $this->createBatch($limit);

                foreach (array_slice($skus, 0, $limit) as $sku) {
                    GenerateProductSeoJob::dispatch($sku, false, $batch->id)->onQueue('default');
                    $dispatched++;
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
    public function runManualCategoryDiscovery(bool $isAuto = false): PrimarySeodiscoveryRun
    {
        $run = PrimarySeodiscoveryRun::create([
            'type'       => 'manual_categories',
            'status'     => 'running',
            'started_at' => now(),
            'metadata'   => ['is_auto' => $isAuto],
        ]);

        try {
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

            // Active categories without fully published SEO
            $categories = DB::table('manual_categories as mc')
                ->where('mc.is_active', true)
                ->where(function ($q) {
                    $q->whereNull('mc.seo_status')
                      ->orWhere('mc.seo_status', 'none')
                      ->orWhere('mc.seo_status', 'draft')
                      ->orWhere(function ($q2) {
                          // published but incomplete
                          $q2->where('mc.seo_status', 'published')
                             ->where(fn ($q3) =>
                                 $q3->whereNull('mc.seo_title')->orWhere('mc.seo_title', '')
                                    ->orWhereNull('mc.seo_description')->orWhere('mc.seo_description', '')
                                    ->orWhereNull('mc.h1')->orWhere('mc.h1', '')
                             );
                      });
                })
                ->pluck('mc.id')
                ->toArray();

            // Filter out categories with zero products (including children)
            $nonEmpty = [];
            foreach ($categories as $catId) {
                $childIds = DB::table('manual_categories')
                    ->where('parent_id', $catId)
                    ->where('is_active', true)
                    ->pluck('id')
                    ->toArray();
                $count = DB::table('product_manual_categories')
                    ->whereIn('manual_category_id', array_merge([$catId], $childIds))
                    ->count();
                if ($count > 0) {
                    $nonEmpty[] = $catId;
                }
            }

            $found      = count($nonEmpty);
            $toDispatch = min($found, $remaining);
            $dispatched = 0;
            $skipped    = $found - $toDispatch;

            if ($toDispatch > 0) {
                $batch = SeoGenerationBatch::create([
                    'type'            => 'manual_category_pipeline',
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
                    GenerateManualCategorySeoJob::dispatch($catId, false, $batch->id)->onQueue('default');
                    $dispatched++;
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

        $dispatchedToday = PrimarySeodiscoveryRun::where('type', 'catalog')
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
