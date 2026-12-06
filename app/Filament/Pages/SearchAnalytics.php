<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\GscClicksChartWidget;
use App\Filament\Widgets\GscStatsWidget;
use App\Models\GscSetting;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class SearchAnalytics extends Page
{
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-presentation-chart-line';
    protected static ?string $navigationLabel = 'Аналитика поиска';
    protected static ?int    $navigationSort  = 11;

    protected Width|string|null $maxContentWidth = Width::Full;

    public string $period   = '28';
    public string $dateFrom = '';
    public string $dateTo   = '';

    public function getTitle(): string { return 'Аналитика поиска (GSC)'; }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    public function mount(): void
    {
        $this->applyPeriod();
    }

    public function applyPeriod(): void
    {
        if ($this->period === 'custom') {
            // dateFrom/dateTo set manually
            return;
        }
        $days = (int) $this->period;
        $this->dateTo   = now()->subDays(2)->toDateString();
        $this->dateFrom = now()->subDays($days + 2)->toDateString();
    }

    public function updatedPeriod(): void
    {
        $this->applyPeriod();
    }

    public function content(Schema $schema): Schema
    {
        $setting = GscSetting::active();

        if (!$setting) {
            return $schema->components([
                Section::make('GSC не настроен')
                    ->description('Перейдите в раздел «Настройки GSC» для настройки Google Search Console.')
                    ->schema([]),
            ]);
        }

        return $schema->components([
            // Period selector
            Section::make('Период')
                ->schema([
                    Select::make('period')
                        ->label('Период')
                        ->options([
                            '7'   => 'Последние 7 дней',
                            '28'  => 'Последние 28 дней',
                            '90'  => 'Последние 90 дней',
                            '365' => 'Последние 12 месяцев',
                        ])
                        ->default('28')
                        ->live()
                        ->afterStateUpdated(fn () => $this->applyPeriod()),
                ])
                ->columns(3),

            // KPI stats widget placeholder
            Section::make('Итоги за период')
                ->schema([
                    \Filament\Forms\Components\Placeholder::make('kpi')
                        ->label('')
                        ->content(fn () => $this->renderKpi($setting))
                        ->columnSpanFull(),
                ]),

            // Chart section
            Section::make('Динамика кликов и показов')
                ->schema([
                    \Filament\Forms\Components\Placeholder::make('chart_notice')
                        ->label('')
                        ->content(fn () => $this->renderChartHtml($setting))
                        ->columnSpanFull(),
                ]),

            // Tabs: Queries / Pages / Countries+Devices / Sync log
            Tabs::make('analytics_tabs')
                ->tabs([
                    Tabs\Tab::make('Запросы')
                        ->schema([
                            \Filament\Forms\Components\Placeholder::make('queries_table')
                                ->label('')
                                ->content(fn () => $this->renderQueriesTable($setting))
                                ->columnSpanFull(),
                        ]),

                    Tabs\Tab::make('Страницы')
                        ->schema([
                            \Filament\Forms\Components\Placeholder::make('pages_table')
                                ->label('')
                                ->content(fn () => $this->renderPagesTable($setting))
                                ->columnSpanFull(),
                        ]),

                    Tabs\Tab::make('Страны и устройства')
                        ->schema([
                            Grid::make(2)->schema([
                                \Filament\Forms\Components\Placeholder::make('countries_table')
                                    ->label('По странам')
                                    ->content(fn () => $this->renderCountriesTable($setting)),
                                \Filament\Forms\Components\Placeholder::make('devices_table')
                                    ->label('По устройствам')
                                    ->content(fn () => $this->renderDevicesTable($setting)),
                            ]),
                        ]),

                    Tabs\Tab::make('Журнал синков')
                        ->schema([
                            \Filament\Forms\Components\Placeholder::make('sync_log')
                                ->label('')
                                ->content(fn () => $this->renderSyncLog($setting))
                                ->columnSpanFull(),
                        ]),
                ]),
        ]);
    }

    private function renderKpi(GscSetting $setting): HtmlString
    {
        try {
            $totals = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                ->selectRaw('SUM(clicks) as clicks, SUM(impressions) as impressions')
                ->first();

            $clicks      = (int) ($totals?->clicks ?? 0);
            $impressions = (int) ($totals?->impressions ?? 0);
            $ctr         = $impressions > 0 ? round($clicks / $impressions * 100, 2) : 0.0;

            $avgPos = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                ->whereRaw('impressions > 0')
                ->selectRaw('SUM(position * impressions) / SUM(impressions) as avg_pos')
                ->value('avg_pos');
            $avgPos = $avgPos ? round((float) $avgPos, 1) : '—';

        } catch (\Throwable) {
            $clicks = $impressions = 0;
            $ctr = 0.0;
            $avgPos = '—';
        }

        $card = fn (string $label, string $value, string $bg, string $fg) =>
            "<div style=\"background:{$bg};border-radius:0.5rem;padding:1rem;text-align:center;min-width:0\">" .
            "<div style=\"font-size:1.5rem;font-weight:700;color:{$fg}\">{$value}</div>" .
            "<div style=\"font-size:0.875rem;color:#6b7280;margin-top:0.25rem\">{$label}</div></div>";

        return new HtmlString(
            '<div style="display:grid;grid-template-columns:repeat(4,1fr);gap:1rem">' .
            $card('Клики', number_format($clicks, 0, '.', ' '), '#f0fdf4', '#15803d') .
            $card('Показы', number_format($impressions, 0, '.', ' '), '#eff6ff', '#1d4ed8') .
            $card('CTR', $ctr . '%', '#fefce8', '#854d0e') .
            $card('Средняя позиция', (string) $avgPos, '#faf5ff', '#7e22ce') .
            '</div>'
        );
    }

    private function renderChartHtml(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_daily_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                ->orderBy('date')
                ->get(['date', 'clicks', 'impressions']);
        } catch (\Throwable) {
            $rows = collect();
        }

        if ($rows->isEmpty()) {
            return new HtmlString('<span class="text-sm text-gray-400">Нет данных за выбранный период. Запустите синхронизацию.</span>');
        }

        $labels      = $rows->pluck('date')->map(fn ($d) => substr($d, 5))->toJson();
        $clicks      = $rows->pluck('clicks')->toJson();
        $impressions = $rows->pluck('impressions')->toJson();

        $id   = 'gsc-chart-' . uniqid();
        $fn   = 'gscInit' . str_replace('-', '', str_replace('gsc-chart-', '', $id));
        return new HtmlString(<<<HTML
<script>
function {$fn}(attempt) {
  attempt = attempt || 0;
  if (typeof Chart === 'undefined') {
    if (attempt < 40) setTimeout(function(){ {$fn}(attempt + 1); }, 100);
    return;
  }
  var el = document.getElementById('{$id}');
  if (!el) return;
  if (el._gscChart) { el._gscChart.destroy(); }
  el._gscChart = new Chart(el, {
    type: 'line',
    data: {
      labels: {$labels},
      datasets: [
        {label:'Клики',data:{$clicks},borderColor:'#22c55e',backgroundColor:'rgba(34,197,94,0.1)',tension:0.3,fill:true},
        {label:'Показы',data:{$impressions},borderColor:'#3b82f6',backgroundColor:'rgba(59,130,246,0.08)',tension:0.3,fill:true,yAxisID:'impressions'}
      ]
    },
    options: {
      responsive:true,maintainAspectRatio:false,
      scales:{y:{beginAtZero:true,position:'left'},impressions:{beginAtZero:true,position:'right',grid:{drawOnChartArea:false}}}
    }
  });
}
</script>
<div x-data x-init="{$fn}()" style="position:relative;height:280px">
  <canvas id="{$id}"></canvas>
</div>
HTML);
    }

    private function renderQueriesTable(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_query_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                ->selectRaw('query, SUM(clicks) as clicks, SUM(impressions) as impressions, SUM(clicks)/NULLIF(SUM(impressions),0)*100 as ctr, SUM(position*impressions)/NULLIF(SUM(impressions),0) as position')
                ->groupBy('query')
                ->orderByDesc('clicks')
                ->limit(100)
                ->get();
        } catch (\Throwable) {
            return new HtmlString('<span class="text-sm text-gray-400">Нет данных</span>');
        }

        return $this->renderStatsTable($rows, ['Запрос', 'Клики', 'Показы', 'CTR%', 'Позиция'], fn ($r) => [
            e($r->query), $r->clicks, $r->impressions,
            round($r->ctr ?? 0, 2) . '%',
            round($r->position ?? 0, 1),
        ]);
    }

    private function renderPagesTable(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                ->selectRaw('page, entity_type, entity_id, SUM(clicks) as clicks, SUM(impressions) as impressions, SUM(clicks)/NULLIF(SUM(impressions),0)*100 as ctr, SUM(position*impressions)/NULLIF(SUM(impressions),0) as position')
                ->groupBy('page', 'entity_type', 'entity_id')
                ->orderByDesc('clicks')
                ->limit(100)
                ->get();
        } catch (\Throwable) {
            return new HtmlString('<span class="text-sm text-gray-400">Нет данных</span>');
        }

        return $this->renderStatsTable($rows, ['Страница', 'Тип', 'Клики', 'Показы', 'CTR%', 'Позиция'], fn ($r) => [
            '<span class="text-xs">' . e(parse_url($r->page, PHP_URL_PATH) ?? $r->page) . '</span>',
            $r->entity_type ?? '—',
            $r->clicks, $r->impressions,
            round($r->ctr ?? 0, 2) . '%',
            round($r->position ?? 0, 1),
        ]);
    }

    private function renderCountriesTable(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_country_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                ->selectRaw('country, SUM(clicks) as clicks, SUM(impressions) as impressions')
                ->groupBy('country')
                ->orderByDesc('clicks')
                ->limit(30)
                ->get();
        } catch (\Throwable) {
            return new HtmlString('<span class="text-sm text-gray-400">Нет данных</span>');
        }

        return $this->renderStatsTable($rows, ['Страна', 'Клики', 'Показы'], fn ($r) => [
            strtoupper($r->country), $r->clicks, $r->impressions,
        ]);
    }

    private function renderDevicesTable(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_device_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                ->selectRaw('device, SUM(clicks) as clicks, SUM(impressions) as impressions')
                ->groupBy('device')
                ->orderByDesc('clicks')
                ->limit(10)
                ->get();
        } catch (\Throwable) {
            return new HtmlString('<span class="text-sm text-gray-400">Нет данных</span>');
        }

        return $this->renderStatsTable($rows, ['Устройство', 'Клики', 'Показы'], fn ($r) => [
            ucfirst($r->device), $r->clicks, $r->impressions,
        ]);
    }

    private function renderSyncLog(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_sync_logs')
                ->where('gsc_setting_id', $setting->id)
                ->orderByDesc('id')
                ->limit(20)
                ->get();
        } catch (\Throwable) {
            return new HtmlString('<span class="text-sm text-gray-400">Нет данных</span>');
        }

        return $this->renderStatsTable($rows, ['Тип', 'Статус', 'C', 'По', 'Строк', 'Запущен', 'Ошибка'], fn ($r) => [
            $r->type,
            $r->status,
            $r->date_from ?? '—',
            $r->date_to   ?? '—',
            $r->rows_imported,
            $r->started_at ? substr($r->started_at, 0, 16) : '—',
            $r->error_message ? '<span class="text-red-500 text-xs">' . e(substr($r->error_message, 0, 80)) . '</span>' : '—',
        ]);
    }

    private function renderStatsTable($rows, array $headers, callable $rowMapper): HtmlString
    {
        if ($rows->isEmpty()) {
            return new HtmlString('<span class="text-sm text-gray-400">Нет данных за выбранный период</span>');
        }

        $ths = implode('', array_map(fn ($h) =>
            "<th class=\"px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider\">{$h}</th>",
            $headers
        ));

        $trs = $rows->map(function ($row) use ($rowMapper) {
            $cells = $rowMapper($row);
            $tds = implode('', array_map(fn ($c) =>
                "<td class=\"px-3 py-2 text-sm text-gray-700 dark:text-gray-300 whitespace-nowrap\">{$c}</td>",
                $cells
            ));
            return "<tr class=\"hover:bg-gray-50 dark:hover:bg-gray-800\">{$tds}</tr>";
        })->implode('');

        return new HtmlString(
            '<div class="overflow-x-auto">' .
            '<table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">' .
            "<thead class=\"bg-gray-50 dark:bg-gray-800\"><tr>{$ths}</tr></thead>" .
            "<tbody class=\"bg-white dark:bg-gray-900 divide-y divide-gray-200 dark:divide-gray-700\">{$trs}</tbody>" .
            '</table></div>'
        );
    }
}
