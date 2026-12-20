<?php

namespace App\Filament\Widgets;

use App\Models\GscSetting;
use Carbon\Carbon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\On;

class GscStatsWidget extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    public string $dateFrom = '';

    public string $dateTo = '';

    #[On('gscPeriodChanged')]
    public function updatePeriod(string $dateFrom, string $dateTo): void
    {
        $this->dateFrom = $dateFrom;
        $this->dateTo = $dateTo;
    }

    protected function getStats(): array
    {
        $setting = GscSetting::active();
        if (! $setting) {
            return [
                Stat::make('GSC не настроен', '—')
                    ->description('Настройте подключение в «Настройки GSC»')
                    ->color('gray'),
            ];
        }

        $dateFrom = $this->dateFrom ?: now()->subDays(30)->toDateString();
        $dateTo = $this->dateTo ?: now()->subDays(2)->toDateString();

        $start = Carbon::parse($dateFrom);
        $days = (int) $start->diffInDays(Carbon::parse($dateTo), true) + 1;
        $summary = static fn ($from, $to) => DB::table('gsc_daily_stats')
            ->where('gsc_setting_id', $setting->id)->whereBetween('date', [$from, $to])
            ->selectRaw('COUNT(*) AS n, SUM(clicks) AS clicks, SUM(impressions) AS impressions,
                SUM(position * impressions) * 1.0 / NULLIF(SUM(impressions),0) AS pos')->first();
        $now = $summary($dateFrom, $dateTo);
        if (! $now->n) {
            return [Stat::make('Нет данных за выбранный период', '—')->color('gray')];
        }
        $prev = $summary($start->copy()->subDays($days)->toDateString(), $start->copy()->subDay()->toDateString());
        $ctr = static fn ($row) => $row->impressions ? round(100 * $row->clicks / $row->impressions, 2) : null;
        $metric = static function ($title, $a, $b, $suffix = '', $inverse = false) use ($prev, $now, $days) {
            $compare = $prev->n == $days && $now->n == $days && $a !== null && $b !== null;
            $direction = $compare ? ($a <=> $b) * ($inverse ? -1 : 1) : 0;
            $label = ! $compare ? 'Недостаточно данных для сравнения' : 'Без изменений';
            if ($direction) {
                $label = $inverse ? ($direction > 0 ? 'Позиция улучшилась' : 'Позиция снизилась')
                    : ($b ? sprintf('%+.1f%% к предыдущему периоду', 100 * ($a - $b) / $b) : 'Рост с нуля');
            }

            return Stat::make($title, $a === null ? '—' : $a.$suffix)->description($label)
                ->color(match ($direction) {
                    1 => 'success',-1 => 'danger',default => 'gray'
                });
        };

        return [
            $metric('Клики', $now->clicks, $prev->clicks),
            $metric('Показы', $now->impressions, $prev->impressions),
            $metric('CTR', $ctr($now), $ctr($prev), '%'),
            $metric('Средняя позиция', $now->pos ? round($now->pos, 1) : null, $prev->pos ? round($prev->pos, 1) : null, '', true),
        ];
    }
}
