<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\GscClicksChartWidget;
use App\Filament\Widgets\GscStatsWidget;
use App\Models\GscSetting;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Livewire as SchemaLivewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class SearchAnalytics extends Page
{
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-presentation-chart-line';
    protected static ?string $navigationLabel = 'Поисковая аналитика';
    protected static ?int    $navigationSort  = 11;

    protected Width|string|null $maxContentWidth = Width::Full;

    public string $period   = '28';
    public ?string $dateFrom = '';
    public ?string $dateTo   = '';

    // ── Page metadata ────────────────────────────────────────────────────────

    public function getTitle(): string { return 'Аналитика поиска (GSC)'; }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    // ── Period management ────────────────────────────────────────────────────

    public function mount(): void
    {
        $this->applyPeriod();
    }

    public function updatedPeriod(): void
    {
        $this->applyPeriod();
    }

    private function applyPeriod(): void
    {
        if ($this->period === 'custom') {
            return;
        }

        $bounds = DB::table('gsc_daily_stats')
            ->where('gsc_setting_id', GscSetting::active()?->id)
            ->selectRaw('MIN(date) AS earliest, MAX(date) AS latest')->first();
        $this->dateTo = $bounds->latest ?? now()->subDays(2)->toDateString();
        $days = in_array($this->period, ['7','28','90','180','365'], true) ? (int) $this->period : 28;
        $this->dateFrom = $this->period === 'all'
            ? ($bounds->earliest ?? $this->dateTo)
            : Carbon::parse($this->dateTo)->subDays($days - 1)->toDateString();
    }

    private function validRange(): bool
    {
        return validator(['start' => $this->dateFrom, 'end' => $this->dateTo], [
            'start' => 'required|date_format:Y-m-d',
            'end' => 'required|date_format:Y-m-d|after_or_equal:start',
        ])->passes();
    }

    // ── Page content ─────────────────────────────────────────────────────────

    public function content(Schema $schema): Schema
    {
        $setting = GscSetting::active();

        if (!$setting) {
            return $schema->components([
                Section::make('GSC не настроен')
                    ->description('Перейдите в «Настройки GSC» и подключите Google Search Console.')
                    ->schema([]),
            ]);
        }

        $widgetData = fn () => ['dateFrom' => $this->dateFrom, 'dateTo' => $this->dateTo];

        return $schema->components([
            // Alpine gscTable helper — defined once, persisted by wire:ignore
            \Filament\Forms\Components\Placeholder::make('gsc_table_fn')
                ->hiddenLabel()
                ->content(fn () => $this->gscTableFnScript())
                ->columnSpanFull(),

            // 1. Period selector + status bar (MUST be first)
            Section::make('Период')
                ->schema([
                    Select::make('period')
                        ->label('Период')
                        ->options([
                            '7'      => 'Последние 7 дней',
                            '28'     => 'Последние 28 дней',
                            '90'     => 'Последние 90 дней',
                            '180'    => 'Последние 6 месяцев',
                            '365'    => 'Последние 12 месяцев',
                            'all'    => 'Все данные',
                            'custom' => 'Произвольный',
                        ])
                        ->selectablePlaceholder(false)
                        ->default('28')
                        ->live(),
                    DatePicker::make('dateFrom')
                        ->label('С')
                        ->hidden(fn () => $this->period !== 'custom')
                        ->live(),
                    DatePicker::make('dateTo')
                        ->label('По')
                        ->hidden(fn () => $this->period !== 'custom')
                        ->live(),
                    \Filament\Forms\Components\Placeholder::make('period_info')
                        ->hiddenLabel()
                        ->content(fn () => $this->validRange() ? $this->renderStatusBar($setting) : 'Укажите обе даты в правильном порядке')
                        ->columnSpanFull(),
                ])
                ->columns(4),

            // 2. KPI stats (inline Livewire component — renders after period selector)
            SchemaLivewire::make(GscStatsWidget::class, $widgetData)
                ->visible(fn () => $this->validRange())
                ->key(fn () => 'gsc-stats-widget-'.$this->dateFrom.'-'.$this->dateTo)
                ->columnSpanFull(),

            // 3. Chart (inline Livewire component — remount with the same range as KPI)
            SchemaLivewire::make(GscClicksChartWidget::class, $widgetData)
                ->visible(fn () => $this->validRange())
                ->key(fn () => 'gsc-chart-widget-'.$this->dateFrom.'-'.$this->dateTo)
                ->columnSpanFull(),

            // 4. Data tabs
            Tabs::make('analytics_tabs')
                ->visible(fn () => $this->validRange())
                ->tabs([
                    Tabs\Tab::make('Сопоставление URL')
                        ->schema([\Filament\Forms\Components\Placeholder::make('mapping')
                            ->hiddenLabel()->content(fn () => $this->renderMapping($setting))]),
                    Tabs\Tab::make('Запросы')
                        ->schema([
                            \Filament\Forms\Components\Placeholder::make('queries_table')
                                ->hiddenLabel()
                                ->content(fn () => $this->renderQueriesSection($setting))
                                ->columnSpanFull(),
                        ]),

                    Tabs\Tab::make('Страницы')
                        ->schema([
                            \Filament\Forms\Components\Placeholder::make('pages_table')
                                ->hiddenLabel()
                                ->content(fn () => $this->renderPagesSection($setting))
                                ->columnSpanFull(),
                        ]),

                    Tabs\Tab::make('Страны')
                        ->schema([
                            \Filament\Forms\Components\Placeholder::make('countries_table')
                                ->hiddenLabel()
                                ->content(fn () => $this->renderCountriesSection($setting))
                                ->columnSpanFull(),
                        ]),

                    Tabs\Tab::make('Устройства')
                        ->schema([
                            \Filament\Forms\Components\Placeholder::make('devices_table')
                                ->hiddenLabel()
                                ->content(fn () => $this->renderDevicesSection($setting))
                                ->columnSpanFull(),
                        ]),

                    Tabs\Tab::make('Журнал синхронизации')
                        ->schema([
                            \Filament\Forms\Components\Placeholder::make('sync_log')
                                ->hiddenLabel()
                                ->content(fn () => $this->renderSyncLogSection($setting))
                                ->columnSpanFull(),
                        ]),
                ]),
        ]);
    }

    // ── Status bar ───────────────────────────────────────────────────────────

    private function renderMapping(GscSetting $setting): HtmlString
    {
        if (!$this->validRange()) return new HtmlString('');
        $data=app(\App\Services\Seo\IndexablePages::class)->coverage($setting->id,$this->dateFrom,$this->dateTo);
        $html='<table style="width:100%;text-align:left"><thead><tr><th>Охват</th><th>Уникальных URL</th><th>Сопоставлено</th><th>Без привязки</th><th>Доля</th></tr></thead><tbody>';
        foreach($data['summary'] as $label=>[$total,$mapped,$unknown,$pct]){
            $html.="<tr><th>$label</th><td>$total</td><td>$mapped</td><td>$unknown</td><td>".($pct===null?'—':$pct.'%').'</td></tr>';
        }
        $html.='</tbody></table><p>Изменение доли за период ';
        $cur=$data['summary']['Выбранный период'][3];
        $prev=$data['summary']['Предыдущий период'][3];
        $html.=($cur===null||$prev===null?'—':sprintf('%+.2f п. п.',$cur-$prev)).'</p>';
        foreach($data['counts'] as $label=>$count) $html.="<span style='margin-right:1rem'>$label · $count</span>";
        $html.='<p>Без привязки в истории или выбранном периоде</p>';
        return new HtmlString($html.$this->alpineTable([
            ['key'=>'page','label'=>'URL','num'=>false,'tr'=>true],
            ['key'=>'type','label'=>'Тип','num'=>false,'tr'=>false],
            ['key'=>'reason','label'=>'Причина','num'=>false,'tr'=>false],
        ],$data['issues'],'mapping-'.$this->dateFrom.'-'.$this->dateTo));
    }

    private function renderStatusBar(GscSetting $setting): HtmlString
    {
        try {
            $lastSync = DB::table('gsc_sync_logs')
                ->where('gsc_setting_id', $setting->id)
                ->where('status', 'completed')
                ->orderByDesc('id')
                ->first(['completed_at', 'rows_imported', 'type']);

            $dailyMin = DB::table('gsc_daily_stats')->where('gsc_setting_id', $setting->id)->min('date');
            $dailyMax = DB::table('gsc_daily_stats')->where('gsc_setting_id', $setting->id)->max('date');
            $dailyCnt = DB::table('gsc_daily_stats')->where('gsc_setting_id', $setting->id)->count();

            $totalRows = $this->dateFrom && $this->dateTo
                ? DB::table('gsc_daily_stats')
                    ->where('gsc_setting_id', $setting->id)
                    ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                    ->count()
                : 0;
        } catch (\Throwable) {
            $lastSync = null;
            $dailyMin = $dailyMax = null;
            $dailyCnt = $totalRows = 0;
        }

        $syncText = $lastSync
            ? Carbon::parse($lastSync->completed_at)->timezone('Asia/Almaty')->format('d.m.Y H:i').' Алматы (UTC+5)'
              . ' (' . ($lastSync->type === 'initial' ? 'полный' : 'инкрем.') . ')'
              . ', ' . number_format((int)$lastSync->rows_imported, 0, '.', ' ') . ' стр.'
            : 'нет данных';

        $dataRange = ($dailyMin && $dailyMax)
            ? Carbon::parse($dailyMin)->format('d.m.Y') . ' — ' . Carbon::parse($dailyMax)->format('d.m.Y')
              . ' (' . $dailyCnt . ' дн.)'
            : '—';

        $period = $this->dateFrom && $this->dateTo
            ? Carbon::parse($this->dateFrom)->format('d.m.Y') . ' — ' . Carbon::parse($this->dateTo)->format('d.m.Y')
            : '—';

        $items = [
            ['Сайт',           htmlspecialchars($setting->site_url ?? '—', ENT_QUOTES)],
            ['Выбранный период', $period],
            ['Строк в периоде', number_format($totalRows, 0, '.', ' ')],
            ['Данные в БД',    $dataRange],
            ['Последняя синхронизация', $syncText],
            ['Давность данных', $dailyMax ? ((int) Carbon::parse($dailyMax)->diffInDays(today(),true)).' дн.' : 'Нет данных'],
        ];

        $html = '<div style="display:flex;flex-wrap:wrap;gap:1rem;font-size:1rem;color:inherit;padding:0.25rem 0">';
        foreach ($items as [$label, $value]) {
            $html .= "<span><strong style=\"color:inherit\">{$label}:</strong>&nbsp;{$value}</span>";
        }
        $html .= '</div>';

        return new HtmlString($html);
    }

    // ── Alpine table JS helper (defined once per page render) ─────────────

    private function gscTableFnScript(): HtmlString
    {
        return new HtmlString(<<<'HTML'
<div id="gsc-table-fn-def" wire:ignore>
<script>
if (!window.gscTable) {
  window.gscTable = function(cfg) {
    return {
      rows: cfg.rows||[], headers: cfg.headers||[],
      search:'', sortCol:cfg.sc||null, sortDir:cfg.sd||'desc',
      perPage:25, page:1,
      minImpr:0, minPos:0, maxPos:999, minCtr:0,

      get filteredRows() {
        var r = this.rows;
        if (this.minImpr>0) r=r.filter(function(x){return+(x.impr||0)>=this.minImpr;}.bind(this));
        if (this.minPos>0)  r=r.filter(function(x){return+(x.pos||0)>=this.minPos;}.bind(this));
        if (this.maxPos<999) r=r.filter(function(x){return+(x.pos||0)<=this.maxPos;}.bind(this));
        if (this.minCtr>0)  r=r.filter(function(x){return+(x.ctr||0)>=this.minCtr;}.bind(this));
        var q=this.search.toLowerCase().trim();
        if (q) r=r.filter(function(row){
          return Object.values(row).some(function(v){return String(v||'').toLowerCase().indexOf(q)!==-1;});
        });
        if (this.sortCol) {
          var col=this.sortCol, d=this.sortDir==='asc'?1:-1;
          r=r.slice().sort(function(a,b){
            var va=a[col]!=null?a[col]:0, vb=b[col]!=null?b[col]:0;
            if(typeof va==='number'&&typeof vb==='number') return (va-vb)*d;
            return String(va).localeCompare(String(vb),'ru')*d;
          });
        }
        return r;
      },
      get paged()      { var s=(this.page-1)*this.perPage; return this.filteredRows.slice(s,s+this.perPage); },
      get totalPages() { return Math.max(1,Math.ceil(this.filteredRows.length/this.perPage)); },
      get total()      { return this.filteredRows.length; },
      sort: function(col) {
        if(this.sortCol===col) this.sortDir=this.sortDir==='asc'?'desc':'asc';
        else { this.sortCol=col; this.sortDir='desc'; }
        this.page=1;
      },
      doSearch: function() { this.page=1; },
      csv: function(fn) {
        var r=this.filteredRows;
        var hs=this.headers.map(function(h){return'"'+h.label.replace(/"/g,'""')+'"';}).join(',');
        var rows=r.map(function(row){
          return this.headers.map(function(h){
            var v=row[h.dk||h.key]; return'"'+String(v!=null?v:'').replace(/"/g,'""')+'"';
          }.bind(this)).join(',');
        }.bind(this));
        var a=document.createElement('a');
        a.href='data:text/csv;charset=utf-8,%EF%BB%BF'+encodeURIComponent(hs+'\n'+rows.join('\n'));
        a.download=(fn||'export')+'.csv';
        document.body.appendChild(a); a.click(); a.remove();
      },
    };
  };
}
</script>
</div>
HTML);
    }

    // ── Generic Alpine table renderer ─────────────────────────────────────

    /**
     * @param array[] $headers  Each: [key, label, num?, dk?, tr?]  (dk = display key override)
     * @param array[] $rows     Pre-formatted rows; numeric sort keys + optional dk display keys
     * @param string  $wireKey  Changes on period change to force Alpine re-init
     * @param array   $opts     showSearch, showCsv, csvFilename, showFilters, showPagination
     */
    private function alpineTable(
        array $headers,
        array $rows,
        string $wireKey,
        array $opts = [],
    ): HtmlString {
        $showSearch    = $opts['search']    ?? true;
        $showCsv       = $opts['csv']       ?? false;
        $csvFilename   = $opts['csvFile']   ?? 'gsc-export';
        $showFilters   = $opts['filters']   ?? false;
        $showPagination = $opts['paging']   ?? true;
        $defaultSort   = $opts['sc']        ?? null;
        $defaultDir    = $opts['sd']        ?? 'desc';

        $cfg = json_encode([
            'rows'    => array_values($rows),
            'headers' => array_values($headers),
            'sc'      => $defaultSort,
            'sd'      => $defaultDir,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_UNICODE);

        $csvBtn = $showCsv
            ? "<button @click=\"csv('{$csvFilename}')\" style=\"padding:0.375rem 0.75rem;background:#f3f4f6;border:1px solid #d1d5db;border-radius:0.375rem;font-size:0.9375rem;cursor:pointer\">↓ CSV</button>"
            : '';

        $searchBar = $showSearch ? <<<HTML
  <div style="display:flex;align-items:center;gap:0.5rem;margin-bottom:0.75rem;flex-wrap:wrap">
    <input type="text" x-model.debounce.400ms="search" @input="doSearch()"
           placeholder="Поиск..."
           style="flex:1;min-width:200px;padding:0.375rem 0.75rem;border:1px solid #d1d5db;border-radius:0.375rem;font-size:0.875rem">
    <select x-model.number="perPage" @change="page=1"
            style="padding:0.375rem 0.5rem;border:1px solid #d1d5db;border-radius:0.375rem;font-size:0.875rem">
      <option value="25">25 / стр.</option>
      <option value="50">50 / стр.</option>
      <option value="100">100 / стр.</option>
    </select>
    <span style="font-size:0.75rem;color:#6b7280;white-space:nowrap" x-text="total+' строк'"></span>
    {$csvBtn}
  </div>
HTML : '';

        $filtersHtml = $showFilters ? <<<'HTML'
  <div style="display:flex;align-items:center;gap:1rem;margin-bottom:0.75rem;flex-wrap:wrap;font-size:0.9375rem;color:#6b7280">
    <label style="display:flex;align-items:center;gap:0.375rem">Мин. показов:
      <input type="number" x-model.number="minImpr" min="0" @input="page=1"
             style="width:70px;padding:0.25rem 0.5rem;border:1px solid #d1d5db;border-radius:0.25rem"></label>
    <label style="display:flex;align-items:center;gap:0.375rem">Позиция от:
      <input type="number" x-model.number="minPos" min="0" max="100" step="0.1" @input="page=1"
             style="width:60px;padding:0.25rem 0.5rem;border:1px solid #d1d5db;border-radius:0.25rem"></label>
    <label style="display:flex;align-items:center;gap:0.375rem">до:
      <input type="number" x-model.number="maxPos" min="0" max="999" step="0.1" @input="page=1"
             style="width:60px;padding:0.25rem 0.5rem;border:1px solid #d1d5db;border-radius:0.25rem"></label>
    <label style="display:flex;align-items:center;gap:0.375rem">Мин. CTR %:
      <input type="number" x-model.number="minCtr" min="0" max="100" step="0.1" @input="page=1"
             style="width:60px;padding:0.25rem 0.5rem;border:1px solid #d1d5db;border-radius:0.25rem"></label>
    <button @click="minImpr=0;minPos=0;maxPos=999;minCtr=0;page=1"
            style="padding:0.25rem 0.5rem;border:1px solid #d1d5db;border-radius:0.25rem;cursor:pointer;background:#fff">Сброс</button>
  </div>
HTML : '';

        $pagination = $showPagination ? <<<'HTML'
  <div x-show="totalPages>1" style="display:flex;align-items:center;justify-content:space-between;margin-top:0.75rem">
    <button @click="page=Math.max(1,page-1)" :disabled="page===1"
            :style="page===1?'opacity:0.4;cursor:default':''"
            style="padding:0.375rem 0.75rem;border:1px solid #d1d5db;border-radius:0.375rem;cursor:pointer;font-size:0.875rem">← Назад</button>
    <span style="font-size:0.875rem;color:#6b7280" x-text="'Стр. '+page+' из '+totalPages+' ('+total+' строк)'"></span>
    <button @click="page=Math.min(totalPages,page+1)" :disabled="page===totalPages"
            :style="page===totalPages?'opacity:0.4;cursor:default':''"
            style="padding:0.375rem 0.75rem;border:1px solid #d1d5db;border-radius:0.375rem;cursor:pointer;font-size:0.875rem">Вперёд →</button>
  </div>
HTML : '';

        return new HtmlString(<<<HTML
<div wire:key="{$wireKey}">
<div x-data='gscTable({$cfg})'>
{$searchBar}
{$filtersHtml}
<div style="overflow-x:auto;border:1px solid #e5e7eb;border-radius:0.5rem">
  <table style="width:100%;border-collapse:collapse">
    <thead style="background:#f9fafb">
      <tr>
        <template x-for="h in headers" :key="h.key">
          <th @click="sort(h.key)"
              :style="'padding:0.625rem 0.75rem;font-size:0.75rem;font-weight:600;color:inherit;text-transform:uppercase;cursor:pointer;white-space:nowrap;border-bottom:2px solid #e5e7eb;user-select:none;text-align:'+(h.num?'right':'left')">
            <span x-text="h.label"></span>
            <span x-show="sortCol===h.key" x-text="sortDir==='asc'?'↑':'↓'" style="color:#6366f1;margin-left:2px"></span>
          </th>
        </template>
      </tr>
    </thead>
    <tbody>
      <template x-if="paged.length===0">
        <tr><td :colspan="headers.length" style="padding:1.5rem;text-align:center;color:#9ca3af;font-size:0.875rem">Нет данных за выбранный период</td></tr>
      </template>
      <template x-for="(row,ri) in paged" :key="ri">
        <tr :style="ri%2===0?'background:#fff':'background:#f9fafb'">
          <template x-for="h in headers" :key="h.key">
            <td :style="'padding:0.5rem 0.75rem;font-size:0.875rem;color:inherit;border-bottom:1px solid #f3f4f6;'+(h.num?'text-align:right;':'')+(h.tr!==false?'max-width:280px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;':'')"
                :title="h.tr!==false?String(row[h.key]!=null?row[h.key]:''):''"
                x-html="row[h.dk||h.key]!=null?String(row[h.dk||h.key]):'—'">
            </td>
          </template>
        </tr>
      </template>
    </tbody>
  </table>
</div>
{$pagination}
</div>
</div>
HTML);
    }

    // ── Queries tab ──────────────────────────────────────────────────────────

    private function renderQueriesSection(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_query_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                ->selectRaw('
                    query,
                    SUM(clicks) as clicks,
                    SUM(impressions) as impressions,
                    SUM(clicks)/NULLIF(SUM(impressions),0)*100 as ctr,
                    SUM(position*impressions)/NULLIF(SUM(impressions),0) as position
                ')
                ->groupBy('query')
                ->orderByDesc('clicks')
                ->limit(500)
                ->get();
        } catch (\Throwable) {
            return new HtmlString('<span style="color:#9ca3af;font-size:0.875rem">Нет данных</span>');
        }

        $mapped = $rows->map(fn ($r) => [
            'query'     => htmlspecialchars($r->query ?? '', ENT_QUOTES, 'UTF-8'),
            'clicks'    => (int) $r->clicks,
            'impr'      => (int) $r->impressions,
            'ctr'       => round((float)($r->ctr ?? 0), 4),
            'pos'       => round((float)($r->position ?? 0), 2),
            'd_clicks'  => number_format((int) $r->clicks, 0, '.', ' '),
            'd_impr'    => number_format((int) $r->impressions, 0, '.', ' '),
            'd_ctr'     => round((float)($r->ctr ?? 0), 2) . '%',
            'd_pos'     => number_format((float)($r->position ?? 0), 1, '.', ''),
        ])->toArray();

        $headers = [
            ['key' => 'query',  'label' => 'Запрос',  'num' => false, 'tr' => true],
            ['key' => 'clicks', 'dk' => 'd_clicks', 'label' => 'Клики',   'num' => true, 'tr' => false],
            ['key' => 'impr',   'dk' => 'd_impr',   'label' => 'Показы',  'num' => true, 'tr' => false],
            ['key' => 'ctr',    'dk' => 'd_ctr',    'label' => 'CTR',     'num' => true, 'tr' => false],
            ['key' => 'pos',    'dk' => 'd_pos',    'label' => 'Позиция', 'num' => true, 'tr' => false],
        ];

        $wireKey = 'queries-' . substr(md5($this->dateFrom . $this->dateTo), 0, 8);

        return $this->alpineTable($headers, $mapped, $wireKey, [
            'search'  => true,
            'csv'     => true,
            'csvFile' => 'gsc-queries',
            'filters' => true,
            'paging'  => true,
            'sc'      => 'clicks',
            'sd'      => 'desc',
        ]);
    }

    // ── Pages tab ────────────────────────────────────────────────────────────

    private function renderPagesSection(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_page_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                ->selectRaw('
                    page, entity_type, entity_id,
                    SUM(clicks) as clicks,
                    SUM(impressions) as impressions,
                    SUM(clicks)/NULLIF(SUM(impressions),0)*100 as ctr,
                    SUM(position*impressions)/NULLIF(SUM(impressions),0) as position
                ')
                ->groupBy('page', 'entity_type', 'entity_id')
                ->orderByDesc('clicks')
                ->limit(300)
                ->get();
        } catch (\Throwable) {
            return new HtmlString('<span style="color:#9ca3af;font-size:0.875rem">Нет данных</span>');
        }

        $mapped = $rows->map(function ($r) {
            $path = htmlspecialchars(
                parse_url($r->page ?? '', PHP_URL_PATH) ?? $r->page ?? '—',
                ENT_QUOTES, 'UTF-8'
            );

            $typeLabel = match ($r->entity_type) {
                'product'  => 'Товар',
                'category' => 'Kaspi-категория',
                'manual_category' => 'Ручная категория',
                'page' => 'Коммерческая страница',
                default    => 'Прочее',
            };

            $editHtml = $this->entityEditHtml($r->entity_type, $r->entity_id);

            return [
                'page'      => $path,
                'page_full' => htmlspecialchars($r->page ?? '', ENT_QUOTES, 'UTF-8'),
                'type'      => $typeLabel,
                'edit'      => $editHtml,
                'clicks'    => (int) $r->clicks,
                'impr'      => (int) $r->impressions,
                'ctr'       => round((float)($r->ctr ?? 0), 4),
                'pos'       => round((float)($r->position ?? 0), 2),
                'd_clicks'  => number_format((int) $r->clicks, 0, '.', ' '),
                'd_impr'    => number_format((int) $r->impressions, 0, '.', ' '),
                'd_ctr'     => round((float)($r->ctr ?? 0), 2) . '%',
                'd_pos'     => number_format((float)($r->position ?? 0), 1, '.', ''),
            ];
        })->toArray();

        $headers = [
            ['key' => 'page',   'label' => 'Страница', 'num' => false, 'tr' => true],
            ['key' => 'type',   'label' => 'Тип',      'num' => false, 'tr' => false],
            ['key' => 'edit',   'label' => '✏',        'num' => false, 'tr' => false],
            ['key' => 'clicks', 'dk' => 'd_clicks', 'label' => 'Клики',   'num' => true, 'tr' => false],
            ['key' => 'impr',   'dk' => 'd_impr',   'label' => 'Показы',  'num' => true, 'tr' => false],
            ['key' => 'ctr',    'dk' => 'd_ctr',    'label' => 'CTR',     'num' => true, 'tr' => false],
            ['key' => 'pos',    'dk' => 'd_pos',    'label' => 'Позиция', 'num' => true, 'tr' => false],
        ];

        $wireKey = 'pages-' . substr(md5($this->dateFrom . $this->dateTo), 0, 8);

        return $this->alpineTable($headers, $mapped, $wireKey, [
            'search' => true,
            'csv'    => true,
            'csvFile' => 'gsc-pages',
            'paging' => true,
            'sc'     => 'clicks',
        ]);
    }

    // ── Countries tab ────────────────────────────────────────────────────────

    private function renderCountriesSection(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_country_stats')
                ->where('gsc_setting_id', $setting->id)
                ->whereBetween('date', [$this->dateFrom, $this->dateTo])
                ->selectRaw('country, SUM(clicks) as clicks, SUM(impressions) as impressions')
                ->groupBy('country')
                ->orderByDesc('clicks')
                ->limit(50)
                ->get();
        } catch (\Throwable) {
            return new HtmlString('<span style="color:#9ca3af;font-size:0.875rem">Нет данных</span>');
        }

        $totalClicks = $rows->sum('clicks');

        $mapped = $rows->map(fn ($r) => [
            'country'  => self::countryName(strtoupper($r->country ?? '')),
            'code'     => strtoupper($r->country ?? '—'),
            'clicks'   => (int) $r->clicks,
            'impr'     => (int) $r->impressions,
            'ctr'      => $totalClicks > 0 ? round((int)$r->clicks / $totalClicks * 100, 1) : 0.0,
            'd_clicks' => number_format((int) $r->clicks, 0, '.', ' '),
            'd_impr'   => number_format((int) $r->impressions, 0, '.', ' '),
            'd_share'  => $totalClicks > 0 ? round((int)$r->clicks / $totalClicks * 100, 1) . '%' : '—',
        ])->toArray();

        $headers = [
            ['key' => 'country',  'label' => 'Страна',  'num' => false, 'tr' => false],
            ['key' => 'code',     'label' => 'Код',     'num' => false, 'tr' => false],
            ['key' => 'clicks',   'dk' => 'd_clicks',  'label' => 'Клики',  'num' => true, 'tr' => false],
            ['key' => 'impr',     'dk' => 'd_impr',    'label' => 'Показы', 'num' => true, 'tr' => false],
            ['key' => 'ctr',      'dk' => 'd_share',   'label' => '% кликов', 'num' => true, 'tr' => false],
        ];

        $wireKey = 'countries-' . substr(md5($this->dateFrom . $this->dateTo), 0, 8);

        return $this->alpineTable($headers, $mapped, $wireKey, [
            'search' => false,
            'paging' => false,
            'sc'     => 'clicks',
        ]);
    }

    // ── Devices tab ──────────────────────────────────────────────────────────

    private function renderDevicesSection(GscSetting $setting): HtmlString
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
            return new HtmlString('<span style="color:#9ca3af;font-size:0.875rem">Нет данных</span>');
        }

        $totalClicks = $rows->sum('clicks');

        $mapped = $rows->map(fn ($r) => [
            'device'   => self::deviceName($r->device ?? ''),
            'clicks'   => (int) $r->clicks,
            'impr'     => (int) $r->impressions,
            'ctr'      => $totalClicks > 0 ? round((int)$r->clicks / $totalClicks * 100, 1) : 0.0,
            'd_clicks' => number_format((int) $r->clicks, 0, '.', ' '),
            'd_impr'   => number_format((int) $r->impressions, 0, '.', ' '),
            'd_share'  => $totalClicks > 0 ? round((int)$r->clicks / $totalClicks * 100, 1) . '%' : '—',
        ])->toArray();

        $headers = [
            ['key' => 'device',  'label' => 'Устройство', 'num' => false, 'tr' => false],
            ['key' => 'clicks',  'dk' => 'd_clicks', 'label' => 'Клики',    'num' => true, 'tr' => false],
            ['key' => 'impr',    'dk' => 'd_impr',   'label' => 'Показы',   'num' => true, 'tr' => false],
            ['key' => 'ctr',     'dk' => 'd_share',  'label' => '% кликов', 'num' => true, 'tr' => false],
        ];

        $wireKey = 'devices-' . substr(md5($this->dateFrom . $this->dateTo), 0, 8);

        return $this->alpineTable($headers, $mapped, $wireKey, [
            'search' => false,
            'paging' => false,
            'sc'     => 'clicks',
        ]);
    }

    // ── Sync log tab ─────────────────────────────────────────────────────────

    private function renderSyncLogSection(GscSetting $setting): HtmlString
    {
        try {
            $rows = DB::table('gsc_sync_logs')
                ->where('gsc_setting_id', $setting->id)
                ->orderByDesc('id')
                ->limit(30)
                ->get();
        } catch (\Throwable) {
            return new HtmlString('<span style="color:#9ca3af;font-size:0.875rem">Нет данных</span>');
        }

        $mapped = $rows->map(fn ($r) => [
            'type'      => $r->type === 'initial' ? 'Полный' : 'Инкрем.',
            'status'    => $r->status,
            'd_status'  => $this->syncStatusBadge($r->status),
            'from'      => $r->date_from ?? '—',
            'to'        => $r->date_to   ?? '—',
            'rows'      => (int) ($r->rows_imported ?? 0),
            'd_rows'    => number_format((int)($r->rows_imported ?? 0), 0, '.', ' '),
            'started'   => $r->started_at ? Carbon::parse($r->started_at)->format('d.m H:i') : '—',
            'error'     => $r->error_message
                ? '<span style="color:#ef4444;font-size:0.75rem" title="' . htmlspecialchars($r->error_message, ENT_QUOTES) . '">'
                  . htmlspecialchars(mb_substr($r->error_message, 0, 100), ENT_QUOTES) . '</span>'
                : '',
        ])->toArray();

        $headers = [
            ['key' => 'type',    'label' => 'Тип',     'num' => false, 'tr' => false],
            ['key' => 'status',  'dk' => 'd_status', 'label' => 'Статус',  'num' => false, 'tr' => false],
            ['key' => 'from',    'label' => 'С',       'num' => false, 'tr' => false],
            ['key' => 'to',      'label' => 'По',      'num' => false, 'tr' => false],
            ['key' => 'rows',    'dk' => 'd_rows',   'label' => 'Строк',   'num' => true,  'tr' => false],
            ['key' => 'started', 'label' => 'Старт',   'num' => false, 'tr' => false],
            ['key' => 'error',   'label' => 'Ошибка',  'num' => false, 'tr' => true],
        ];

        $wireKey = 'synclog-' . substr(md5(now()->format('YmdH')), 0, 8);

        return $this->alpineTable($headers, $mapped, $wireKey, [
            'search' => false,
            'paging' => false,
        ]);
    }

    // ── Helper: entity edit link ─────────────────────────────────────────────

    private function entityEditHtml(?string $entityType, ?string $entityId): string
    {
        if (!$entityType || !$entityId) {
            return '—';
        }

        $url = match ($entityType) {
            'product'  => "/admin/products/{$entityId}/edit",
            'category' => "/admin/categories/{$entityId}/edit",
            default    => null,
        };

        if (!$url) {
            return '—';
        }

        return '<a href="' . $url . '" target="_blank" style="color:#6366f1;text-decoration:none" title="Редактировать">✏</a>';
    }

    // ── Helper: sync status badge ────────────────────────────────────────────

    private function syncStatusBadge(string $status): string
    {
        return match ($status) {
            'completed' => '<span style="display:inline-block;padding:0.125rem 0.5rem;border-radius:9999px;background:#dcfce7;color:#15803d;font-size:0.75rem;font-weight:600">Завершён</span>',
            'running'   => '<span style="display:inline-block;padding:0.125rem 0.5rem;border-radius:9999px;background:#fef9c3;color:#854d0e;font-size:0.75rem;font-weight:600">В работе</span>',
            'failed'    => '<span style="display:inline-block;padding:0.125rem 0.5rem;border-radius:9999px;background:#fee2e2;color:#991b1b;font-size:0.75rem;font-weight:600">Ошибка</span>',
            default     => '<span style="display:inline-block;padding:0.125rem 0.5rem;border-radius:9999px;background:#f3f4f6;color:#6b7280;font-size:0.75rem">' . htmlspecialchars($status) . '</span>',
        };
    }

    // ── Helper: country names (ISO 3166-1 alpha-3) ───────────────────────────

    private static function countryName(string $code): string
    {
        return match ($code) {
            'KAZ' => 'Казахстан',
            'RUS' => 'Россия',
            'UKR' => 'Украина',
            'BLR' => 'Беларусь',
            'UZB' => 'Узбекистан',
            'KGZ' => 'Кыргызстан',
            'TJK' => 'Таджикистан',
            'TKM' => 'Туркменистан',
            'AZE' => 'Азербайджан',
            'ARM' => 'Армения',
            'GEO' => 'Грузия',
            'MDA' => 'Молдова',
            'DEU' => 'Германия',
            'USA' => 'США',
            'GBR' => 'Великобритания',
            'TUR' => 'Турция',
            'CHN' => 'Китай',
            default => $code,
        };
    }

    // ── Helper: device names ─────────────────────────────────────────────────

    private static function deviceName(string $device): string
    {
        return match (strtolower($device)) {
            'mobile'  => 'Мобильные устройства',
            'desktop' => 'Компьютеры',
            'tablet'  => 'Планшеты',
            default   => ucfirst($device),
        };
    }
}
