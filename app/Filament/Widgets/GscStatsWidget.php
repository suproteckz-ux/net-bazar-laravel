<?php

namespace App\Filament\Widgets;

use App\Models\GscSetting;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;

class GscStatsWidget extends StatsOverviewWidget
{
    protected static bool $isLazy = false;
    protected ?string $pollingInterval = null;
    protected int | string | array $columnSpan = 'full';

    public string $dateFrom = '';
    public string $dateTo   = '';

    protected function getStats(): array
    {
        $setting = GscSetting::active();
        if (!$setting) {
            return [
                Stat::make('GSC не настроен', '—')
                    ->description('Перейдите в «Поисковая аналитика» для настройки')
                    ->color('gray'),
            ];
        }

        $dateFrom = $this->dateFrom ?: now()->subDays(28)->toDateString();
        $dateTo   = $this->dateTo   ?: now()->subDays(2)->toDateString();

        try {
            $totals = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$dateFrom, $dateTo])
                ->selectRaw('SUM(clicks) as clicks, SUM(impressions) as impressions')
                ->first();

            $clicks      = (int) ($totals?->clicks ?? 0);
            $impressions = (int) ($totals?->impressions ?? 0);
            $ctr         = $impressions > 0 ? round($clicks / $impressions * 100, 2) : 0.0;

            $avgPosition = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$dateFrom, $dateTo])
                ->whereRaw('impressions > 0')
                ->selectRaw('SUM(position * impressions) / SUM(impressions) as avg_pos')
                ->value('avg_pos');

            $avgPosition = $avgPosition ? round((float) $avgPosition, 1) : 0.0;

        } catch (\Throwable) {
            $clicks = $impressions = 0;
            $ctr = $avgPosition = 0.0;
        }

        return [
            Stat::make('Клики', number_format($clicks, 0, '.', ' '))
                ->description("За период {$dateFrom} — {$dateTo}")
                ->color($clicks > 0 ? 'success' : 'gray'),

            Stat::make('Показы', number_format($impressions, 0, '.', ' '))
                ->color($impressions > 0 ? 'info' : 'gray'),

            Stat::make('CTR', $ctr . '%')
                ->description('clicks / impressions × 100%')
                ->color($ctr > 2 ? 'success' : ($ctr > 0 ? 'warning' : 'gray')),

            Stat::make('Средняя позиция', $avgPosition > 0 ? $avgPosition : '—')
                ->description('Взвешенное по показам')
                ->color($avgPosition > 0 && $avgPosition <= 10 ? 'success' : ($avgPosition > 0 ? 'warning' : 'gray')),
        ];
    }
}
