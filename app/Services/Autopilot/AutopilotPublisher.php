<?php

namespace App\Services\Autopilot;

use App\Models\AutopilotMonitoring;
use App\Models\AutopilotOpportunity;
use App\Models\AutopilotOptimization;
use App\Models\GscSetting;
use App\Models\SeoRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AutopilotPublisher
{
    /**
     * Create an AutopilotOptimization record from AI output.
     * Does NOT publish yet — call publish() separately.
     *
     * @param array $mergedScenarios  All scenarios that contributed to this optimization (from deduplication).
     */
    public function createOptimization(AutopilotOpportunity $opp, array $aiResult, array $mergedScenarios = []): AutopilotOptimization
    {
        $response    = $aiResult['response'];
        $previousSeo = $this->snapshotCurrentSeo($opp->entity_type, $opp->entity_id);

        return AutopilotOptimization::create([
            'opportunity_id'      => $opp->id,
            'entity_type'         => $opp->entity_type,
            'entity_id'           => $opp->entity_id,
            'scenario'            => $opp->scenario,
            'merged_scenarios'    => !empty($mergedScenarios) ? $mergedScenarios : null,
            'ai_model'            => $aiResult['ai_model'],
            'ai_model_role'       => $aiResult['ai_model_role'],
            'ai_prompt_version'   => $aiResult['ai_prompt_version'],
            'ai_input_tokens'     => $aiResult['ai_input_tokens'],
            'ai_output_tokens'    => $aiResult['ai_output_tokens'],
            'ai_cost_usd'         => $aiResult['ai_cost_usd'],
            'status'              => 'validating',
            'proposed_changes'    => $response,
            'previous_seo'        => $previousSeo,
            'optimization_reason' => $response['optimization_reason'] ?? null,
            'gsc_queries_used'    => $aiResult['gsc_queries_used'] ?? null,
            'run_id'              => $opp->run_id,
        ]);
    }

    /**
     * Apply validated changes to the live SEO fields.
     * Records SeoRevision entries, creates monitoring record, invalidates caches.
     */
    public function publish(AutopilotOptimization $opt, array $validationResult): void
    {
        $response = $opt->proposed_changes;
        $action   = $response['action'] ?? 'optimize';

        if ($action === 'skip') {
            $opt->update([
                'status'          => 'rejected',
                'rejection_reason'=> 'AI счёл текущее SEO оптимальным: ' . ($response['skip_reason'] ?? ''),
            ]);
            return;
        }

        if (!$validationResult['is_valid']) {
            $opt->update([
                'status'              => 'rejected',
                'rejection_reason'    => implode('; ', $validationResult['errors']),
                'validation_errors'   => $validationResult['errors'],
                'validation_warnings' => $validationResult['warnings'],
            ]);
            return;
        }

        // Version conflict check: compare current SEO with what we snapshotted
        $currentSeo = $this->snapshotCurrentSeo($opt->entity_type, $opt->entity_id);
        if ($this->detectConflict($opt->previous_seo, $currentSeo)) {
            $opt->update([
                'status'          => 'rejected',
                'rejection_reason'=> 'Конфликт версий: SEO изменилось вручную после анализа.',
            ]);
            Log::info("AutopilotPublisher: version conflict for {$opt->entity_type}:{$opt->entity_id}");
            return;
        }

        DB::transaction(function () use ($opt, $response, $validationResult, $currentSeo) {
            $changes = [
                'seo_title'            => $response['seo_title'],
                'meta_description'     => $response['meta_description'],
                'h1'                   => $response['h1'],
                'editorial_description'=> $response['editorial_description'] ?? null,
            ];

            if ($opt->entity_type === 'product') {
                $this->publishProduct($opt->entity_id, $changes);
            } elseif ($opt->entity_type === 'manual_category') {
                $manual = DB::table('manual_categories')->where('id',$opt->entity_id)->where('is_active',1)
                    ->whereNotIn('id',DB::table('supplier_categories')->where('indexable',false)->select('manual_category_id'));
                if (!(clone $manual)->lockForUpdate()->exists()) {
                    throw new \RuntimeException('Категория недоступна для оптимизации');
                }
                $manual->update(['seo_title'=>$changes['seo_title'],'seo_description'=>$changes['meta_description'],
                    'h1'=>$changes['h1'],'seo_status'=>'published','updated_at'=>now()]);
            } else {
                $this->publishCategory($opt->entity_id, $changes);
            }

            foreach (['seo_title', 'meta_description', 'h1'] as $field) {
                if (!empty($changes[$field])) {
                    SeoRevision::record(
                        entityType: $opt->entity_type,
                        entityId:   $opt->entity_id,
                        field:      $field,
                        oldValue:   $currentSeo[$field] ?? null,
                        newValue:   $changes[$field],
                        source:     'autopilot',
                        aiModel:    $opt->ai_model,
                        status:     'published',
                    );
                }
            }

            $opt->update([
                'status'              => 'published',
                'published_seo'       => $changes,
                'published_at'        => now(),
                'validation_warnings' => $validationResult['warnings'],
                'validation_errors'   => [],
            ]);

            $this->createMonitoring($opt);
        });

        $this->invalidateCaches($opt->entity_type, $opt->entity_id);
    }

    private function publishProduct(string $sku, array $changes): void
    {
        DB::table('product_seo_overrides')->updateOrInsert(
            ['sku' => $sku],
            [
                'seo_title'                   => $changes['seo_title'],
                'meta_description'            => $changes['meta_description'],
                'h1'                          => $changes['h1'],
                'draft_editorial_description' => $changes['editorial_description'],
                'status'                      => 'published',
                'ai_generated'                => true,
                'ai_model'                    => null, // will be in autopilot_optimizations
                'generated_at'                => now(),
                'approved_at'                 => now(),
                'approved_by'                 => 'autopilot',
            ]
        );

        if (!empty($changes['editorial_description'])) {
            DB::table('products')
                ->where('sku', $sku)
                ->update(['editorial_description' => $changes['editorial_description']]);
        }
    }

    private function publishCategory(string $categoryId, array $changes): void
    {
        DB::table('kaspi_category_overrides')->updateOrInsert(
            ['category_id' => $categoryId],
            [
                'seo_title'        => $changes['seo_title'],
                'meta_description' => $changes['meta_description'],
                'h1'               => $changes['h1'],
                'seo_text'         => $changes['editorial_description'] ?? null,
                'seo_status'       => 'published',
                'seo_ai_generated' => true,
                'updated_at'       => now(),
            ]
        );
    }

    private function createMonitoring(AutopilotOptimization $opt): void
    {
        $gscId   = GscSetting::where('is_active', true)->value('id');
        $pageUrl = $opt->opportunity?->page_url;

        $baselineTo   = now()->subDays(2);
        $baselineFrom = $baselineTo->copy()->subDays(27);

        $baseline = ['clicks' => 0, 'impressions' => 0, 'ctr' => 0.0, 'position' => 0.0];

        if ($gscId && $pageUrl) {
            try {
                $row = DB::table('gsc_page_stats')
                    ->where('gsc_setting_id', $gscId)
                    ->where('page', $pageUrl)
                    ->whereBetween('date', [$baselineFrom->toDateString(), $baselineTo->toDateString()])
                    ->selectRaw(
                        'SUM(clicks) as clicks, SUM(impressions) as impressions,
                         SUM(clicks)/NULLIF(SUM(impressions),0) as ctr,
                         SUM(impressions*position)/NULLIF(SUM(impressions),0) as position'
                    )
                    ->first();

                if ($row) {
                    $baseline = [
                        'clicks'      => (int)   ($row->clicks ?? 0),
                        'impressions' => (int)   ($row->impressions ?? 0),
                        'ctr'         => (float) ($row->ctr ?? 0),
                        'position'    => (float) ($row->position ?? 0),
                    ];
                }
            } catch (\Throwable) {}
        }

        AutopilotMonitoring::create([
            'optimization_id'    => $opt->id,
            'entity_type'        => $opt->entity_type,
            'entity_id'          => $opt->entity_id,
            'page_url'           => $pageUrl,
            'gsc_setting_id'     => $gscId,
            'baseline_period_from'=> $baselineFrom->toDateString(),
            'baseline_period_to'  => $baselineTo->toDateString(),
            'baseline_clicks'    => $baseline['clicks'],
            'baseline_impressions'=> $baseline['impressions'],
            'baseline_ctr'       => $baseline['ctr'],
            'baseline_position'  => $baseline['position'],
            'status'             => 'monitoring',
            'status_updated_at'  => now(),
        ]);
    }

    private function snapshotCurrentSeo(string $entityType, string $entityId): array
    {
        try {
            if ($entityType === 'product') {
                $row = DB::table('product_seo_overrides')
                    ->where('sku', $entityId)
                    ->select('seo_title', 'meta_description', 'h1')
                    ->first();
            } elseif ($entityType === 'manual_category') {
                $row = DB::table('manual_categories')->where('id',$entityId)
                    ->select('seo_title','seo_description as meta_description','h1')->first();
            } else {
                $row = DB::table('kaspi_category_overrides')
                    ->where('category_id', $entityId)
                    ->select('seo_title', 'meta_description', 'h1')
                    ->first();
            }
            return $row ? array_filter((array) $row, fn ($v) => $v !== null) : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function detectConflict(array $snapshotAtAnalysis, array $currentState): bool
    {
        foreach (['seo_title', 'meta_description', 'h1'] as $field) {
            $old = $snapshotAtAnalysis[$field] ?? null;
            $cur = $currentState[$field] ?? null;
            if ($old !== $cur) {
                return true;
            }
        }
        return false;
    }

    private function invalidateCaches(string $entityType, string $entityId): void
    {
        try {
            \App\Http\Controllers\SitemapController::forgetProductCache();
        } catch (\Throwable) {}
    }
}
