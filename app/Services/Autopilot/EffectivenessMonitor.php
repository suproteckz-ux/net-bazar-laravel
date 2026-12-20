<?php

namespace App\Services\Autopilot;

use App\Models\AutopilotMonitoring;
use App\Models\AutopilotOptimization;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EffectivenessMonitor
{
    // Positive: clicks +10% AND (impressions +5% OR position improved 0.5+)
    private const POSITIVE_CLICKS_DELTA    = 0.10;
    private const POSITIVE_IMPRESSIONS_DELTA = 0.05;
    private const POSITIVE_POSITION_DELTA   = 0.5; // improvement (position decrease)

    // Negative: clicks -15% for 28-day+ checkpoint
    private const NEGATIVE_CLICKS_DELTA = -0.15;

    public function runCheckpoints(): int
    {
        $checked = 0;

        AutopilotMonitoring::whereNull('cp56_checked_at')->whereIn('status',['monitoring','insufficient_data','positive','neutral','negative'])
            ->with('optimization')
            ->get()
            ->each(function (AutopilotMonitoring $m) use (&$checked) {
                try {
                    $pending = $m->pendingCheckpoints();
                    if (empty($pending)) return;

                    foreach ($pending as $days) {
                        $this->fillCheckpoint($m, $days);
                        $checked++;
                    }

                    $m->refresh();
                    $this->updateStatus($m);
                } catch (\Throwable $e) {
                    Log::warning("EffectivenessMonitor: checkpoint failed for monitoring #{$m->id}", [
                        'error' => $e->getMessage(),
                    ]);
                }
            });

        return $checked;
    }

    private function fillCheckpoint(AutopilotMonitoring $m, int $days): void
    {
        $opt = $m->optimization;
        if (!$opt || !$opt->published_at) return;

        $gscId   = $m->gsc_setting_id;
        $pageUrl = $m->page_url;

        if (!$gscId || !$pageUrl) {
            $this->writeCheckpoint($m, $days, null, null, null, null);
            return;
        }

        // Exclude publication day. Wait for the actual GSC watermark.
        $publishedAt = Carbon::parse($opt->published_at);
        $wTo = $publishedAt->copy()->addDays($days);
        $latest = DB::table('gsc_daily_stats')->where('gsc_setting_id',$gscId)->max('date');
        if (($latest ?? now()->subDays(2)->toDateString()) < $wTo->toDateString()) return;
        $wFrom = $wTo->copy()->subDays(min(28,$days)-1);

        try {
            $row = DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $gscId)
                ->where('page', $pageUrl)
                ->whereBetween('date', [$wFrom->toDateString(), $wTo->toDateString()])
                ->selectRaw(
                    'SUM(clicks) as clicks, SUM(impressions) as impressions,
                     1.0*SUM(clicks)/NULLIF(SUM(impressions),0) as ctr,
                     SUM(impressions*position)/NULLIF(SUM(impressions),0) as position'
                )
                ->first();

            $this->writeCheckpoint(
                $m, $days,
                (int)   ($row?->clicks ?? 0),
                (int)   ($row?->impressions ?? 0),
                (float) ($row?->ctr ?? 0),
                (float) ($row?->position ?? 0),
            );
        } catch (\Throwable $e) {
            Log::warning("EffectivenessMonitor: DB query failed for cp{$days}", ['error' => $e->getMessage()]);
            // Retry database failures during the next monitoring run.
        }
    }

    private function writeCheckpoint(AutopilotMonitoring $m, int $days, ?int $clicks, ?int $imps, ?float $ctr, ?float $pos): void
    {
        $m->update([
            "cp{$days}_clicks"      => $clicks,
            "cp{$days}_impressions" => $imps,
            "cp{$days}_ctr"         => $ctr,
            "cp{$days}_position"    => $pos,
            "cp{$days}_checked_at"  => now(),
        ]);
    }

    private function updateStatus(AutopilotMonitoring $m): void
    {
        // Use the most mature available checkpoint
        $checkpoint = $this->mostMatureCheckpoint($m);
        if ($checkpoint === null) {
            return; // no data yet
        }

        ['clicks' => $cpClicks, 'impressions' => $cpImps, 'position' => $cpPos, 'days' => $cpDays] = $checkpoint;

        $fraction = min(28,$cpDays)/28;
        $baseClicks = $m->baseline_clicks*$fraction;
        $baseImps   = $m->baseline_impressions*$fraction;
        $basePos    = $m->baseline_position;

        // Never classify an early or empty window as a decline.
        if ($cpDays < 14 || $cpImps < 5 || $baseImps < 5 || $cpClicks === null || $baseClicks < 1) {
            $status = 'insufficient_data';
        } else {
            $clicksDelta = $baseClicks > 0 ? ($cpClicks - $baseClicks) / $baseClicks : 0;
            $impsDelta   = $baseImps   > 0 ? ($cpImps   - $baseImps)   / $baseImps   : 0;
            $posDelta    = $basePos > 0 && $cpPos > 0 ? $basePos   - $cpPos       : 0; // positive = improved

            $isPositive = $clicksDelta >= self::POSITIVE_CLICKS_DELTA
                && ($impsDelta >= self::POSITIVE_IMPRESSIONS_DELTA || $posDelta >= self::POSITIVE_POSITION_DELTA);

            $isNegative = $cpDays >= 28 && $clicksDelta <= self::NEGATIVE_CLICKS_DELTA;

            if ($isPositive) {
                $status = 'positive';
            } elseif ($isNegative) {
                $status = 'negative';
            } else {
                // For early checkpoints (7/14 days) without clear signal — stay monitoring
                $status = $cpDays >= 28 ? 'neutral' : 'monitoring';
            }
        }

        if ($m->status !== $status) {
            $m->update(['status' => $status, 'status_updated_at' => now()]);
        }
    }

    private function mostMatureCheckpoint(AutopilotMonitoring $m): ?array
    {
        foreach ([56, 28, 14, 7] as $days) {
            if ($m->{"cp{$days}_checked_at"} !== null) {
                return [
                    'days'        => $days,
                    'clicks'      => $m->{"cp{$days}_clicks"},
                    'impressions' => $m->{"cp{$days}_impressions"},
                    'ctr'         => $m->{"cp{$days}_ctr"},
                    'position'    => $m->{"cp{$days}_position"},
                ];
            }
        }
        return null;
    }

    /** Generate scaling recommendations based on monitoring results. */
    public function buildScalingRecommendations(): array
    {
        $monitored    = AutopilotMonitoring::whereIn('status', ['monitoring', 'positive', 'neutral', 'negative', 'insufficient_data'])->count();
        $positive     = AutopilotMonitoring::where('status', 'positive')->count();
        $negative     = AutopilotMonitoring::where('status', 'negative')->count();
        $neutral      = AutopilotMonitoring::where('status', 'neutral')->count();

        if ($monitored === 0) {
            return ['Недостаточно данных для рекомендаций по масштабированию.'];
        }

        $positivePct = round($positive / $monitored * 100);
        $recommendations = [];

        if ($positive >= 3 && $positivePct >= 60) {
            $recommendations[] = "✓ Положительная динамика у {$positivePct}% оптимизированных страниц — рассмотрите увеличение лимита (max_pages_per_day).";
            $recommendations[] = "✓ Рассмотрите активацию дополнительной модели (ai_quality_model_enabled) для страниц с высоким трафиком.";
        } elseif ($negative > $positive) {
            $recommendations[] = "⚠ Больше страниц с отрицательной динамикой ({$negative}) чем с положительной ({$positive}) — не рекомендуется увеличивать масштаб.";
            $recommendations[] = "⚠ Пересмотрите пороги анализа (min_impressions_low_ctr, ctr_low_threshold) и промпт автопилота.";
        } else {
            $recommendations[] = "→ Нейтральный результат — сохраните текущие настройки, дождитесь 28/56-дневных данных.";
        }

        return $recommendations;
    }
}
