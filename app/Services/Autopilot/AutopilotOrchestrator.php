<?php

namespace App\Services\Autopilot;

use App\Exceptions\BudgetLimitException;
use App\Models\AutopilotOpportunity;
use App\Models\AutopilotRun;
use App\Models\AutopilotSetting;
use App\Models\GscSetting;
use Illuminate\Support\Facades\Log;

class AutopilotOrchestrator
{
    private AutopilotSetting $setting;

    public function __construct()
    {
        $this->setting = AutopilotSetting::current();
    }

    /**
     * Run the daily autopilot cycle:
     * 1. Data suitability check
     * 2. Opportunity analysis
     * 3. AI optimization + validation + publication (up to max_pages_per_day)
     * 4. Effectiveness monitoring checkpoint
     */
    public function runDailyCycle(): AutopilotRun
    {
        $run = AutopilotRun::create(['type' => 'cycle', 'status' => 'queued']);
        $run->markRunning();

        try {
            $gsc = GscSetting::active();

            // Step 1: Data suitability
            $checker  = new GscDataSuitabilityChecker();
            $report   = $checker->check($gsc);

            if (!$report['is_suitable']) {
                $run->markFailed('Данные GSC не готовы: ' . implode('; ', $report['blocking_issues']));
                Log::info('Autopilot: data not suitable', $report['blocking_issues']);
                return $run;
            }

            // Step 2: Opportunity analysis
            $analyzer     = new SeoOpportunityAnalyzer($this->setting);
            $opportunities = $analyzer->analyze($gsc, $run);

            $oppsFound = $opportunities->count();
            $run->update(['pages_analyzed' => $oppsFound, 'opportunities_found' => $oppsFound]);

            // Step 3: Optimize top N actionable opportunities
            $actionable = $opportunities
                ->filter(fn ($o) => $o->status === 'pending')
                ->sortByDesc('priority_score')
                ->take($this->setting->max_pages_per_day);

            $optimizer  = new AutopilotAiOptimizer($this->setting);
            $validator  = new SeoChangeValidator();
            $publisher  = new AutopilotPublisher();

            $optimized = 0;
            $published = 0;
            $totalCost = 0.0;

            foreach ($actionable as $opp) {
                try {
                    $opp->markProcessing();

                    $aiResult  = $optimizer->optimize($opp);
                    $opt       = $publisher->createOptimization($opp, $aiResult);

                    $validation = $validator->validate($aiResult['response'], $opp->entity_type, $opp->entity_id);
                    $opt->update(['validation_warnings' => $validation['warnings']]);

                    if ($this->setting->auto_publish) {
                        $publisher->publish($opt, $validation);
                    }

                    $optimized++;
                    if ($opt->fresh()->status === 'published') {
                        $published++;
                        $opp->markOptimized();
                    } elseif ($opt->fresh()->status === 'rejected') {
                        $reason = $opt->fresh()->rejection_reason ?? 'validation failed';
                        $opp->markSkipped($reason);
                    }

                    $totalCost += (float) $aiResult['ai_cost_usd'];

                } catch (BudgetLimitException $e) {
                    $opp->markSkipped('Бюджет автопилота: ' . $e->getMessage());
                    Log::info("Autopilot: budget limit reached", ['opp' => $opp->id, 'msg' => $e->getMessage()]);
                    break;
                } catch (\Throwable $e) {
                    $opp->markSkipped('Ошибка: ' . mb_substr($e->getMessage(), 0, 300));
                    Log::warning("Autopilot: optimization failed", ['opp' => $opp->id, 'error' => $e->getMessage()]);
                }
            }

            // Step 4: Effectiveness monitoring
            $monitor = new EffectivenessMonitor();
            $checked = $monitor->runCheckpoints();

            $run->markCompleted([
                'pages_optimized'  => $optimized,
                'pages_published'  => $published,
                'ai_cost_usd'      => round($totalCost, 6),
                'metadata'         => [
                    'monitoring_checked'  => $checked,
                    'data_warnings'       => $report['warnings'],
                    'available_days'      => $report['data_ranges']['gsc_daily_stats']['row_count'] ?? 0,
                    'entity_mapping'      => $report['entity_mapping'],
                ],
            ]);

            Log::info("Autopilot cycle completed", [
                'optimized' => $optimized, 'published' => $published, 'cost' => $totalCost,
            ]);

        } catch (\Throwable $e) {
            $run->markFailed($e->getMessage());
            Log::error("Autopilot cycle failed", ['error' => $e->getMessage()]);
        }

        return $run;
    }

    /**
     * Run only effectiveness monitoring (can be called independently).
     */
    public function runMonitoringOnly(): AutopilotRun
    {
        $run = AutopilotRun::create(['type' => 'monitoring', 'status' => 'queued']);
        $run->markRunning();

        try {
            $monitor = new EffectivenessMonitor();
            $checked = $monitor->runCheckpoints();
            $run->markCompleted(['metadata' => ['checkpoints_processed' => $checked]]);
        } catch (\Throwable $e) {
            $run->markFailed($e->getMessage());
        }

        return $run;
    }

    /**
     * Store baseline stats when autopilot is first enabled.
     * Called from the Filament page when is_enabled is toggled to true.
     */
    public function lockBaseline(): void
    {
        if ($this->setting->baseline_date) return; // already locked

        $gsc = GscSetting::active();
        if (!$gsc) return;

        try {
            $stats = \Illuminate\Support\Facades\DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $gsc->id)
                ->whereBetween('date', [now()->subDays(28)->toDateString(), now()->subDays(2)->toDateString()])
                ->selectRaw('SUM(clicks) as clicks, SUM(impressions) as impressions,
                    SUM(clicks)/NULLIF(SUM(impressions),0) as ctr,
                    SUM(impressions*position)/NULLIF(SUM(impressions),0) as position')
                ->first();

            $this->setting->update([
                'baseline_date'  => today()->toDateString(),
                'baseline_stats' => [
                    'clicks'      => (int)   ($stats?->clicks ?? 0),
                    'impressions' => (int)   ($stats?->impressions ?? 0),
                    'ctr'         => (float) ($stats?->ctr ?? 0),
                    'position'    => (float) ($stats?->position ?? 0),
                    'period_days' => 28,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning("Autopilot: could not lock baseline", ['error' => $e->getMessage()]);
        }
    }
}
