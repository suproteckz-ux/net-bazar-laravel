<?php

namespace App\Filament\Pages;

use App\Jobs\GenerateAutopilotReportJob;
use App\Jobs\RunAutopilotCycleJob;
use App\Models\AutopilotBaselineHistory;
use App\Models\AutopilotReport;
use App\Models\AutopilotRun;
use App\Models\AutopilotSetting;
use App\Models\GscSetting;
use App\Services\Autopilot\AutopilotOrchestrator;
use App\Services\Autopilot\GscDataSuitabilityChecker;
use App\Services\Autopilot\SeoOpportunityAnalyzer;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class SeoAutopilot extends Page
{
    protected static \BackedEnum|string|null $navigationIcon  = 'heroicon-o-rocket-launch';
    protected static ?string                 $navigationLabel = 'SEO Автопилот';
    protected static ?int                    $navigationSort  = 40;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getTitle(): string { return 'SEO Автопилот'; }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    // ─── Settings properties ──────────────────────────────────────────

    public bool   $is_enabled                = false;
    public string $run_time                  = '03:00';
    public int    $analysis_period_days      = 28;
    public int    $min_impressions_low_ctr   = 100;
    public int    $min_impressions_position  = 50;
    public float  $ctr_low_threshold         = 2.0; // shown as % in UI
    public float  $position_growth_min       = 4.0;
    public float  $position_growth_max       = 20.0;
    public int    $decline_check_weeks       = 3;
    public int    $max_pages_per_day         = 5;
    public int    $min_days_between_changes  = 28;
    public bool   $protect_successful_pages  = true;
    public bool   $optimize_products         = true;
    public bool   $optimize_categories       = true;
    public bool   $auto_publish              = true;

    // AI model settings
    public string $ai_model                  = '';
    public string $ai_model_quality          = '';
    public bool   $ai_quality_model_enabled  = false;
    public int    $ai_max_tokens             = 1200;
    public int    $ai_timeout_seconds        = 45;
    public int    $ai_retries                = 2;

    // Budget settings
    public string $daily_budget_usd          = '';
    public string $monthly_budget_usd        = '';
    public string $max_cost_per_optimization = '0.05';

    // Primary SEO pipeline
    public bool   $primary_seo_enabled      = false;
    public int    $daily_primary_limit      = 500;
    public bool   $primary_seo_auto_publish = true;
    public bool   $manual_cat_seo_enabled = false;
    public bool   $kaspi_cat_seo_enabled = false;
    public bool   $new_products_enabled     = false;
    public int    $batch_size               = 50;

    // Sitemap scheduling
    public string $sitemap_update_time      = '01:00';
    public string $sitemap_submit_day       = 'monday';
    public string $sitemap_submit_time      = '01:30';
    public bool   $sitemap_auto_submit      = false;

    // Technical SEO audit scheduling
    public string $tech_audit_time          = '04:00';

    // Weekly report
    public bool   $weekly_report_enabled     = true;
    public string $weekly_report_day         = 'sunday';
    public string $weekly_report_time        = '03:00';

    // Custom prompt
    public string $system_prompt_autopilot   = '';

    // Report generation form
    public string $report_from = '';
    public string $report_to   = '';

    // ─── Mount ───────────────────────────────────────────────────────

    public bool $audit_extended=false;
    public int $audit_batch=5;
    public int $audit_rpm=20;

    public function mount(): void
    {
        try {
            $s = AutopilotSetting::current();
            $this->is_enabled                = (bool) $s->is_enabled;
            $this->run_time                  = $s->run_time ?? '03:00';
            $this->analysis_period_days      = (int) ($s->analysis_period_days ?? 28);
            $this->min_impressions_low_ctr   = (int) ($s->min_impressions_low_ctr ?? 100);
            $this->min_impressions_position  = (int) ($s->min_impressions_position ?? 50);
            $this->ctr_low_threshold         = round((float) ($s->ctr_low_threshold ?? 0.02) * 100, 2);
            $this->position_growth_min       = (float) ($s->position_growth_min ?? 4.0);
            $this->position_growth_max       = (float) ($s->position_growth_max ?? 20.0);
            $this->decline_check_weeks       = (int) ($s->decline_check_weeks ?? 3);
            $this->max_pages_per_day         = (int) ($s->max_pages_per_day ?? 5);
            $this->min_days_between_changes  = (int) ($s->min_days_between_changes ?? 28);
            $this->protect_successful_pages  = (bool) ($s->protect_successful_pages ?? true);
            $this->optimize_products         = (bool) ($s->optimize_products ?? true);
            $this->optimize_categories       = (bool) ($s->optimize_categories ?? true);
            $this->auto_publish              = (bool) ($s->auto_publish ?? true);

            $this->ai_model                  = $s->ai_model ?? '';
            $this->ai_model_quality          = $s->ai_model_quality ?? '';
            $this->ai_quality_model_enabled  = (bool) ($s->ai_quality_model_enabled ?? false);
            $this->ai_max_tokens             = (int) ($s->ai_max_tokens ?? 1200);
            $this->ai_timeout_seconds        = (int) ($s->ai_timeout_seconds ?? 45);
            $this->ai_retries                = (int) ($s->ai_retries ?? 2);

            $this->daily_budget_usd          = (string) ($s->daily_budget_usd ?? '');
            $this->monthly_budget_usd        = (string) ($s->monthly_budget_usd ?? '');
            $this->max_cost_per_optimization = (string) ($s->max_cost_per_optimization ?? '0.05');

            $this->weekly_report_enabled     = (bool) ($s->weekly_report_enabled ?? true);
            $this->weekly_report_day         = $s->weekly_report_day ?? 'sunday';
            $this->weekly_report_time        = $s->weekly_report_time ?? '03:00';
            $this->system_prompt_autopilot   = $s->system_prompt_autopilot ?? '';

            // Primary SEO pipeline
            $this->primary_seo_enabled      = (bool) ($s->primary_seo_enabled ?? false);
            $this->daily_primary_limit      = (int) ($s->daily_primary_limit ?? 500);
            $this->primary_seo_auto_publish = (bool) ($s->primary_seo_auto_publish ?? true);
            $this->manual_cat_seo_enabled = (bool) ($s->manual_cat_seo_enabled ?? false);
            $this->kaspi_cat_seo_enabled = (bool) ($s->kaspi_cat_seo_enabled ?? false);
            $this->new_products_enabled     = (bool) ($s->new_products_enabled ?? false);
            $this->batch_size               = (int) ($s->batch_size ?? 50);

            // Sitemap
            $this->audit_extended=(bool)$s->audit_extended;
            $this->audit_batch=$s->audit_batch ?? 5;
            $this->audit_rpm=$s->audit_rpm ?? 20;
            $this->sitemap_update_time      = $s->sitemap_update_time ?? '01:00';
            $this->sitemap_submit_day       = $s->sitemap_submit_day ?? 'monday';
            $this->sitemap_submit_time      = $s->sitemap_submit_time ?? '01:30';
            $this->sitemap_auto_submit      = (bool) ($s->sitemap_auto_submit ?? false);

            // Tech audit
            $this->tech_audit_time          = $s->tech_audit_time ?? '04:00';
        } catch (\Throwable) {}

        $this->report_to   = now()->subDay()->format('Y-m-d');
        $this->report_from = now()->subDays(7)->format('Y-m-d');
    }

    // ─── Actions ─────────────────────────────────────────────────────

    public function save(): void
    {
        $s = AutopilotSetting::current();

        $wasDisabled = !$s->is_enabled;
        $nowEnabled  = $this->is_enabled;

        $s->update([
            'is_enabled'                => $this->is_enabled,
            'run_time'                  => $this->run_time,
            'analysis_period_days'      => $this->analysis_period_days,
            'min_impressions_low_ctr'   => $this->min_impressions_low_ctr,
            'min_impressions_position'  => $this->min_impressions_position,
            'ctr_low_threshold'         => $this->ctr_low_threshold / 100,
            'position_growth_min'       => $this->position_growth_min,
            'position_growth_max'       => $this->position_growth_max,
            'decline_check_weeks'       => $this->decline_check_weeks,
            'max_pages_per_day'         => max(1, min(500, $this->max_pages_per_day)),
            'min_days_between_changes'  => max(7, $this->min_days_between_changes),
            'protect_successful_pages'  => $this->protect_successful_pages,
            'optimize_products'         => $this->optimize_products,
            'optimize_categories'       => $this->optimize_categories,
            'auto_publish'              => $this->auto_publish,
            'ai_model'                  => $this->ai_model ?: null,
            'ai_model_quality'          => $this->ai_model_quality ?: null,
            'ai_quality_model_enabled'  => $this->ai_quality_model_enabled,
            'ai_max_tokens'             => $this->ai_max_tokens,
            'ai_timeout_seconds'        => $this->ai_timeout_seconds,
            'ai_retries'                => $this->ai_retries,
            'daily_budget_usd'          => $this->daily_budget_usd ?: null,
            'monthly_budget_usd'        => $this->monthly_budget_usd ?: null,
            'max_cost_per_optimization' => $this->max_cost_per_optimization ?: '0.05',
            'weekly_report_enabled'     => $this->weekly_report_enabled,
            'weekly_report_day'         => $this->weekly_report_day,
            'weekly_report_time'        => $this->weekly_report_time,
            'system_prompt_autopilot'   => $this->system_prompt_autopilot ?: null,
            // Primary SEO pipeline
            'primary_seo_enabled'       => $this->primary_seo_enabled,
            'daily_primary_limit'       => max(1, min(1000, $this->daily_primary_limit)),
            'primary_seo_auto_publish'  => $this->primary_seo_auto_publish,
            'manual_cat_seo_enabled'  => $this->manual_cat_seo_enabled,
            'kaspi_cat_seo_enabled'  => $this->kaspi_cat_seo_enabled,
            'new_products_enabled'      => $this->new_products_enabled,
            'batch_size'                => max(1, min(200, $this->batch_size)),
            // Sitemap
            'audit_extended'=>$this->audit_extended,
            'audit_batch'=>max(1,min(8,$this->audit_batch)),
            'audit_rpm'=>max(1,min(60,$this->audit_rpm)),
            'sitemap_update_time'       => $this->sitemap_update_time,
            'sitemap_submit_day'        => $this->sitemap_submit_day,
            'sitemap_submit_time'       => $this->sitemap_submit_time,
            'sitemap_auto_submit'       => $this->sitemap_auto_submit,
            // Tech audit
            'tech_audit_time'           => $this->tech_audit_time,
        ]);

        // Lock baseline when autopilot is first enabled
        if ($wasDisabled && $nowEnabled) {
            try {
                (new AutopilotOrchestrator())->lockBaseline();
            } catch (\Throwable) {}
        }

        Notification::make()->title('Настройки сохранены')->success()->send();
    }

    public function runNow(): void
    {
        if (!AutopilotSetting::isEnabled()) {
            Notification::make()->title('Автопилот выключен')->warning()
                ->body('Включите автопилот в настройках, затем нажмите «Запустить».')->send();
            return;
        }

        RunAutopilotCycleJob::dispatch();

        Notification::make()->title('Запуск поставлен в очередь')
            ->body('Автопилот запущен вручную. Результаты появятся в таблицах ниже.')->success()->send();
    }

    public function generateReport(): void
    {
        $from = $this->report_from ?: now()->subDays(7)->toDateString();
        $to   = $this->report_to   ?: now()->subDay()->toDateString();

        GenerateAutopilotReportJob::dispatch($from, $to);

        Notification::make()->title('Генерация отчёта запущена')
            ->body("Период: {$from} — {$to}. Файл появится во вкладке «Отчёты».")->success()->send();
    }

    /**
     * Dry-run: GSC suitability check + opportunity analysis.
     * No AI calls, no publishing, no budget spent.
     * Works even when autopilot is disabled.
     * All created opportunities are marked 'blocked' at the end to prevent
     * multiple dry-runs from accumulating 'pending' records in the DB.
     */
    public function dryRun(): void
    {
        try {
            $gsc     = GscSetting::active();
            $checker = new GscDataSuitabilityChecker();
            $report  = $checker->check($gsc);

            if (!$report['is_suitable']) {
                Notification::make()
                    ->title('GSC данные не готовы')
                    ->body(implode(' | ', $report['blocking_issues']))
                    ->warning()->send();
                return;
            }

            $mapping = $report['entity_mapping'];
            $run     = AutopilotRun::create(['type' => 'analysis', 'status' => 'running', 'started_at' => now()]);
            $setting = AutopilotSetting::current();

            $analyzer = new SeoOpportunityAnalyzer($setting);
            $opps     = $analyzer->analyze($gsc, $run);

            $found      = $opps->count();
            $pending    = $opps->filter(fn ($o) => $o->status === 'pending')->count();
            $successful = $opps->filter(fn ($o) => $o->status === 'blocked')->count();

            // Per-scenario breakdown (not limited by max_pages_per_day — full picture)
            $byCounts = [
                'low_ctr'          => $opps->where('scenario', 'low_ctr')->count(),
                'position_growth'  => $opps->where('scenario', 'position_growth')->count(),
                'keyword_gap'      => $opps->where('scenario', 'keyword_gap')->count(),
                'performance_drop' => $opps->where('scenario', 'performance_drop')->count(),
            ];

            $run->markCompleted([
                'pages_analyzed'     => $found,
                'opportunities_found'=> $pending,
                'metadata'           => [
                    'dry_run'         => true,
                    'entity_mapping'  => $mapping,
                    'data_warnings'   => $report['warnings'],
                    'scenario_counts' => $byCounts,
                ],
            ]);

            // Block all analysis-run opportunities so multiple dry-runs don't accumulate
            // 'pending' records that could confuse monitoring queries.
            \App\Models\AutopilotOpportunity::where('run_id', $run->id)
                ->where('status', 'pending')
                ->update(['status' => 'blocked', 'skip_reason' => 'Предварительный анализ — не требует действий.']);

            // 7-point breakdown notification
            $lines = [
                "Страниц GSC: {$found}. Возможностей: {$pending}. Успешных (защита): {$successful}.",
                "A «Низкий CTR»: {$byCounts['low_ctr']} · B «Рост позиций»: {$byCounts['position_growth']} · C «Запросы»: {$byCounts['keyword_gap']} · D «Спад»: {$byCounts['performance_drop']}.",
            ];
            if ($mapping['mapping_pct'] < 30 && $mapping['total_pages'] > 10) {
                $pct    = $mapping['mapping_pct'];
                $lines[] = "⚠ Привязка URL: {$pct}% — возможна потеря кандидатов.";
            }
            if (!empty($report['warnings'])) {
                $lines[] = implode(' ', array_slice($report['warnings'], 0, 2));
            }

            Notification::make()
                ->title('Предварительный анализ завершён')
                ->body(implode(' ', $lines))
                ->success()->send();

        } catch (\Throwable $e) {
            Notification::make()
                ->title('Ошибка анализа')
                ->body(mb_substr($e->getMessage(), 0, 200))
                ->danger()->send();
        }
    }

    /**
     * Atomically re-lock baseline: save old baseline to history, clear, then re-lock.
     * Uses AnalysisPeriodResolver so the new baseline matches the actual GSC data window.
     */
    public function relockBaseline(): void
    {
        try {
            DB::transaction(function () {
                $setting = AutopilotSetting::current();

                // Archive the existing baseline before clearing
                if ($setting->baseline_date && is_array($setting->baseline_stats)) {
                    $stats = $setting->baseline_stats;
                    AutopilotBaselineHistory::create([
                        'autopilot_setting_id' => $setting->id,
                        'locked_at'    => $setting->baseline_date,
                        'period_from'  => $stats['period_from'] ?? null,
                        'period_to'    => $stats['period_to']   ?? null,
                        'period_days'  => (int)   ($stats['period_days']  ?? 28),
                        'clicks'       => (int)   ($stats['clicks']       ?? 0),
                        'impressions'  => (int)   ($stats['impressions']  ?? 0),
                        'ctr'          => (float) ($stats['ctr']          ?? 0),
                        'avg_position' => (float) ($stats['position']     ?? 0),
                        'notes'        => 'Перезафиксировано пользователем',
                    ]);
                }

                // Clear baseline so lockBaseline() will proceed
                $setting->update(['baseline_date' => null, 'baseline_stats' => null]);

                // Re-lock using AnalysisPeriodResolver (via refreshed orchestrator)
                (new AutopilotOrchestrator())->lockBaseline();

                // Verify the new baseline was actually set
                if (!$setting->fresh()->baseline_date) {
                    throw new \RuntimeException(
                        'Не удалось зафиксировать baseline — недостаточно данных GSC (< 28 дней).'
                    );
                }
            });

            Notification::make()->title('Базовые данные обновлены')->success()->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Ошибка обновления базовых данных')
                ->body(mb_substr($e->getMessage(), 0, 200))
                ->danger()->send();
        }
    }

    /** Run primary SEO discovery manually. */
    public function runPrimarySeo(): void
    {
        \App\Jobs\DiscoverProductsForPrimarySeoJob::dispatch(false);
        Notification::make()->title('Первичный SEO-пайплайн запущен')
            ->body('Задание поставлено в очередь. Товары без SEO будут обработаны.')->success()->send();
    }

    /** Run new product detection manually. */
    public function runNewProductDetection(): void
    {
        \App\Jobs\DetectNewProductsJob::dispatch();
        Notification::make()->title('Поиск новых товаров запущен')
            ->body('Задание поставлено в очередь.')->success()->send();
    }

    /** Run technical SEO audit manually. */
    public function runTechnicalAudit(): void
    {
        \App\Jobs\RunTechnicalSeoAuditJob::dispatch(false);
        Notification::make()->title('Технический SEO-аудит запущен')
            ->body('Результаты появятся в разделе «Технический аудит».')->success()->send();
    }

    /** Flush sitemap cache (force refresh). */
    public function refreshSitemap(): void
    {
        try {
            \App\Http\Controllers\SitemapController::forgetProductCache();
            Notification::make()->title('Кэш sitemap сброшен')
                ->body('Следующий запрос к sitemap.xml сформирует свежие данные.')->success()->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Ошибка сброса кэша')
                ->body(mb_substr($e->getMessage(), 0, 200))->danger()->send();
        }
    }

    /** Submit sitemap to Google Search Console. */
    public function submitSitemapToGoogle(): void
    {
        \App\Jobs\SubmitSitemapToGscJob::dispatch(false);
        Notification::make()->title('Отправка sitemap в Google')
            ->body('Задание поставлено в очередь. Результат появится в журнале отправок.')->success()->send();
    }

    // ─── Content schema ──────────────────────────────────────────────

    protected function getHeaderActions(): array
    {
        return [\Filament\Actions\Action::make('enableSeo')
            ->label('Включить полный SEO-автопилот')->requiresConfirmation()
            ->modalDescription('Включит генерацию, публикацию и отправку Sitemap в пределах сохранённых лимитов. Сначала сохраните изменения настроек.')
            ->action(function () {
                $issues=app(\App\Services\Seo\SeoStatus::class)->blockers();
                if ($issues) {
                    Notification::make()->title('Автопилот не включён')->body(implode(' · ',$issues))->danger()->persistent()->send();
                    return;
                }
                AutopilotSetting::current()->update(array_fill_keys(['is_enabled','primary_seo_enabled','new_products_enabled',
                    'manual_cat_seo_enabled','kaspi_cat_seo_enabled','optimize_categories','optimize_products',
                    'sitemap_auto_submit','weekly_report_enabled','audit_extended'],true));
                $this->mount();
                Notification::make()->title('Автопилот включён')->success()->send();
            })];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([

            // KPI row
            Placeholder::make('kpi_row')->hiddenLabel()->content(fn () => $this->renderKpiRow()),

            Section::make('Состояние механизмов')->collapsible()->schema([
                Placeholder::make('mechanisms')->hiddenLabel()->content(fn () => view('filament.seo-status')),
            ]),

            // Start/Stop status bar
            Placeholder::make('status_bar')->hiddenLabel()->content(fn () => $this->renderStatusBar()),

            // Data tabs
            Tabs::make('autopilot_tabs')->tabs([
                Tabs\Tab::make('Последние изменения')->schema([
                    Placeholder::make('changes_table')->hiddenLabel()
                        ->content(fn () => $this->renderChangesTable()),
                ]),

                Tabs\Tab::make('Эффективность')->schema([
                    Placeholder::make('monitoring_table')->hiddenLabel()
                        ->content(fn () => $this->renderMonitoringTable()),
                ]),

                Tabs\Tab::make('Отчёты')->schema([
                    Placeholder::make('reports_controls')->hiddenLabel()
                        ->content(fn () => $this->renderReportsControls()),
                    Placeholder::make('reports_table')->hiddenLabel()
                        ->content(fn () => $this->renderReportsTable()),
                ]),
            ]),

            // ─── Settings ─────────────────────────────────────────────
            Section::make('Настройки SEO Автопилота')
                ->collapsible()
                ->collapsed()
                ->schema([
                    Grid::make(2)->schema([

                        // ─ General ───────────────────────────────────
                        Section::make('Основные (GSC-автопилот)')->schema([
                            Toggle::make('is_enabled')->label('Включён'),
                            TextInput::make('run_time')->label('Время запуска (UTC, HH:MM)'),
                            Select::make('analysis_period_days')->label('Период анализа (дней)')
                                ->options([7=>'7',14=>'14',28=>'28',60=>'60',90=>'90'])->native(false),
                            TextInput::make('max_pages_per_day')
                                ->label('Макс. GSC-оптимизаций в сутки')
                                ->helperText('Лимит для GSC-автопилота. Рекомендуется: 50–100.')
                                ->numeric()->minValue(1)->maxValue(500),
                            TextInput::make('min_days_between_changes')->label('Мин. дней между изменениями')->numeric(),
                            Toggle::make('protect_successful_pages')->label('Защищать успешные страницы'),
                            Toggle::make('optimize_products')->label('Оптимизировать товары'),
                            Toggle::make('optimize_categories')->label('Оптимизировать категории'),
                            Toggle::make('auto_publish')->label('Автопубликация'),
                        ]),

                        // ─ Analysis thresholds ────────────────────────
                        Section::make('Пороги анализа')->schema([
                            TextInput::make('min_impressions_low_ctr')->label('Мин. показов (CTR-сценарий)')->numeric(),
                            TextInput::make('min_impressions_position')->label('Мин. показов (рост позиций)')->numeric(),
                            TextInput::make('ctr_low_threshold')->label('Порог низкого CTR (%)')
                                ->numeric()->step(0.1),
                            TextInput::make('position_growth_min')->label('Позиция от (Сценарий B)')->numeric(),
                            TextInput::make('position_growth_max')->label('Позиция до (Сценарий B)')->numeric(),
                            TextInput::make('decline_check_weeks')->label('Недель для Сценария D (спад)')->numeric(),
                        ]),
                    ]),

                    Grid::make(2)->schema([

                        // ─ AI model settings ──────────────────────────
                        Section::make('Настройки AI модели')->schema([
                            TextInput::make('ai_model')
                                ->label('Основная модель автопилота')
                                ->placeholder('По умолчанию — модель из «Настройки AI»')
                                ->helperText('Любое имя модели OpenAI. Не менять при активном мониторинге — нарушает сравнимость результатов.'),
                            TextInput::make('ai_model_quality')
                                ->label('Дополнительная модель (для высокого трафика)')
                                ->placeholder('Необязательно'),
                            Toggle::make('ai_quality_model_enabled')->label('Использовать доп. модель'),
                            TextInput::make('ai_max_tokens')->label('Max tokens')->numeric(),
                            TextInput::make('ai_timeout_seconds')->label('Таймаут (сек.)')->numeric(),
                            TextInput::make('ai_retries')->label('Повторные попытки')->numeric(),
                        ]),

                        // ─ Budget ────────────────────────────────────
                        Section::make('Бюджет автопилота')->schema([
                            TextInput::make('daily_budget_usd')
                                ->label('Суточный бюджет ($)')
                                ->placeholder('Не ограничен')
                                ->numeric()->step(0.01),
                            TextInput::make('monthly_budget_usd')
                                ->label('Месячный бюджет ($)')
                                ->placeholder('Не ограничен')
                                ->numeric()->step(0.01),
                            TextInput::make('max_cost_per_optimization')
                                ->label('Макс. стоимость 1 оптимизации ($)')
                                ->numeric()->step(0.001),
                        ]),
                    ]),

                    // ─ Weekly report ──────────────────────────────────
                    Section::make('Еженедельный отчёт')->schema([
                        Grid::make(3)->schema([
                            Toggle::make('weekly_report_enabled')->label('Включён'),
                            Select::make('weekly_report_day')->label('День')
                                ->options([
                                    'monday'=>'Понедельник','tuesday'=>'Вторник',
                                    'wednesday'=>'Среда','thursday'=>'Четверг',
                                    'friday'=>'Пятница','saturday'=>'Суббота','sunday'=>'Воскресенье',
                                ])->native(false),
                            TextInput::make('weekly_report_time')->label('Время (UTC, HH:MM)'),
                        ]),
                    ]),

                    // ─ Custom prompt ──────────────────────────────────
                    Section::make('Системный промпт автопилота')->schema([
                        Textarea::make('system_prompt_autopilot')
                            ->label('')
                            ->placeholder('Оставьте пустым для использования встроенного промпта.')
                            ->rows(8),
                    ]),

                    // ─ Primary SEO pipeline ───────────────────────────
                    Section::make('Первичное SEO каталога')->schema([
                        Grid::make(3)->schema([
                            Toggle::make('primary_seo_enabled')
                                ->label('Первичный пайплайн')
                                ->helperText('Автоматически находить товары без SEO и ставить в очередь.'),
                            Toggle::make('new_products_enabled')
                                ->label('SEO новых товаров')
                                ->helperText('Ежечасно обнаруживать новые импортированные товары.'),
                            Toggle::make('manual_cat_seo_enabled')->label('SEO новых ручных категорий'),
                            Toggle::make('kaspi_cat_seo_enabled')->label('SEO новых Kaspi-категорий'),
                            Toggle::make('primary_seo_auto_publish')
                                ->label('Автопубликация первичного SEO'),
                        ]),
                        Grid::make(3)->schema([
                            TextInput::make('daily_primary_limit')
                                ->label('Лимит генерации в сутки')
                                ->helperText('Рекомендуется: 500. Безопасно до 1000.')
                                ->numeric()->minValue(1)->maxValue(1000),
                            TextInput::make('batch_size')
                                ->label('Размер пакета')
                                ->helperText('Товаров за один чанк (рекомендуется: 50).')
                                ->numeric()->minValue(1)->maxValue(200),
                        ]),
                    ]),

                    // ─ Sitemap & Technical audit ─────────────────────
                    Section::make('Sitemap и технический аудит')->schema([
                        Grid::make(3)->schema([
                            Toggle::make('sitemap_auto_submit')
                                ->label('Еженедельная отправка sitemap в Google')
                                ->helperText('Требует настроенного GSC.'),
                        ]),
                        Grid::make(4)->schema([
                            TextInput::make('sitemap_update_time')
                                ->label('Время обновления sitemap (UTC, HH:MM)'),
                            Select::make('sitemap_submit_day')->label('День отправки')
                                ->options([
                                    'monday'=>'Понедельник','tuesday'=>'Вторник',
                                    'wednesday'=>'Среда','thursday'=>'Четверг',
                                    'friday'=>'Пятница','saturday'=>'Суббота','sunday'=>'Воскресенье',
                                ])->native(false),
                            TextInput::make('sitemap_submit_time')
                                ->label('Время отправки (UTC, HH:MM)'),
                            Toggle::make('audit_extended')->label('Ежедневная выборочная проверка URL'),
                            TextInput::make('audit_batch')->numeric()->label('URL в пакете (1–8)'),
                            TextInput::make('audit_rpm')->numeric()->label('Запросов в минуту (1–60)'),
                            TextInput::make('tech_audit_time')
                                ->label('Время техаудита (UTC, HH:MM)'),
                        ]),
                    ]),

                    // ─ Save button ────────────────────────────────────
                    Placeholder::make('save_btn')->hiddenLabel()->content(fn () => new HtmlString(
                        '<button wire:click="save" style="display:inline-flex;align-items:center;padding:9px 20px;border-radius:8px;background:#4f46e5;color:#fff;font-size:14px;font-weight:500;border:none;cursor:pointer;line-height:1.4;">'
                        . 'Сохранить настройки</button>'
                    )),
                ]),

            // ─── Manual actions ───────────────────────────────────────
            Section::make('Ручной запуск')
                ->collapsible()->collapsed()
                ->schema([
                    Placeholder::make('manual_actions')->hiddenLabel()
                        ->content(fn () => $this->renderManualActions()),
                ]),
        ]);
    }

    // ─── Render helpers ──────────────────────────────────────────────

    private function renderManualActions(): HtmlString
    {
        $btn = fn (string $action, string $label, string $color = '#3b82f6') =>
            '<button wire:click="' . $action . '" '
            . 'style="display:inline-flex;align-items:center;padding:8px 14px;border-radius:6px;background:' . $color . ';color:#fff;font-size:14px;font-weight:500;border:none;cursor:pointer;margin:4px 4px 4px 0;line-height:1.4;">'
            . e($label) . '</button>';

        $html = $this->apThemeStyles()
            . '<div style="display:flex;flex-wrap:wrap;gap:4px;padding:8px 0;">';
        $html .= $btn('runNow', 'GSC-автопилот', '#3b82f6');
        $html .= $btn('runPrimarySeo', 'Первичное SEO', '#7c3aed');
        $html .= $btn('runNewProductDetection', 'SEO новых товаров', '#0891b2');
        $html .= $btn('runTechnicalAudit', 'Технический аудит', '#059669');
        $html .= $btn('refreshSitemap', 'Обновить sitemap', '#d97706');
        $html .= $btn('submitSitemapToGoogle', 'Отправить в Google', '#dc2626');
        $html .= $btn('dryRun', 'Предварительный анализ', '#6b7280');
        $html .= '</div>'
            . '<p class="nb-ap-muted" style="font-size:14px;margin-top:4px;">'
            . 'Все операции ставятся в очередь. Дублирование предотвращается через uniqueId. '
            . 'Не нажимать несколько раз подряд — повторные нажатия будут проигнорированы очередью.</p>';

        return new HtmlString($html);
    }

    private function apThemeStyles(): string
    {
        return '<style>
.nb-ap-card{border-radius:8px;padding:16px 20px;flex:1;min-width:0;}
.nb-ap-card{background:#f9fafb;border:1px solid #e5e7eb;}
html.dark .nb-ap-card{background:#1f2937;border:none;}
.nb-ap-label{font-size:14px;margin-bottom:4px;}
.nb-ap-label{color:#6b7280;}
html.dark .nb-ap-label{color:#667085;}
.nb-ap-statusbar{border-radius:8px;padding:12px 16px;margin-bottom:12px;font-size:14px;border:1px solid;}
.nb-ap-statusbar{background:#f9fafb;border-color:#e5e7eb;color:#111827;}
html.dark .nb-ap-statusbar{background:#111827;border-color:#374151;color:#d1d5db;}
.nb-ap-th{padding:8px 12px;text-align:left;font-size:14px;text-transform:uppercase;border-bottom-width:1px;}
.nb-ap-th{color:#6b7280;border-bottom-color:#e5e7eb;}
html.dark .nb-ap-th{color:#667085;border-bottom-color:#374151;}
.nb-ap-tr{border-bottom-width:1px;}
.nb-ap-tr{border-bottom-color:#f3f4f6;}
html.dark .nb-ap-tr{border-bottom-color:#1f2937;}
.nb-ap-cell{padding:8px 12px;font-size:14px;}
.nb-ap-cell{color:#111827;}
html.dark .nb-ap-cell{color:#e5e7eb;}
.nb-ap-muted{color:#6b7280;}
html.dark .nb-ap-muted{color:#667085;}
.nb-ap-input{border-radius:6px;padding:6px 10px;font-size:14px;border-width:1px;border-style:solid;}
.nb-ap-input{background:#fff;border-color:#d1d5db;color:#111827;}
html.dark .nb-ap-input{background:#1f2937;border-color:#374151;color:#e5e7eb;}
</style>';
    }

    private function renderKpiRow(): HtmlString
    {
        $since7d = now()->subDays(7);

        $week7Optimized = DB::table('autopilot_optimizations')
            ->where('status', 'published')
            ->where('created_at', '>=', $since7d)
            ->count();

        $monitored   = DB::table('autopilot_monitoring')->count();
        $positive    = DB::table('autopilot_monitoring')->where('status', 'positive')->count();
        $evaluated = DB::table('autopilot_monitoring')->whereIn('status',['positive','neutral','negative'])->count();
        $positivePct = $evaluated > 0 ? round($positive / $evaluated * 100) : null;

        $aiCost7d = DB::table('ai_usage_logs')
            ->where('entity_type', 'like', 'autopilot-%')
            ->whereIn('status', ['success','error'])
            ->where('created_at', '>=', $since7d)
            ->sum('cost_usd');

        $kpis = [
            ['label' => 'Оптимизировано (7 дней)', 'value' => $week7Optimized, 'icon' => '✦', 'color' => '#3b82f6'],
            ['label' => 'Положительная динамика', 'value' => $positivePct !== null ? "{$positivePct}%" : 'Нет данных', 'icon' => '↑', 'color' => '#22c55e'],
            ['label' => 'AI расходы (7 дней)', 'value' => '$' . number_format((float) $aiCost7d, 3), 'icon' => '◎', 'color' => '#f59e0b'],
            ['label' => 'Страниц в мониторинге', 'value' => $monitored, 'icon' => '◉', 'color' => '#8b5cf6'],
        ];

        $cards = '';
        foreach ($kpis as $k) {
            $cards .= '<div class="nb-ap-card">'
                . '<div class="nb-ap-label">' . e($k['label']) . '</div>'
                . '<div style="font-size:32px;font-weight:700;color:' . $k['color'] . ';">' . e($k['value']) . '</div>'
                . '</div>';
        }

        return new HtmlString($this->apThemeStyles() . '<div style="display:flex;flex-wrap:wrap;gap:16px;margin-bottom:8px;">' . $cards . '</div>');
    }

    private function renderStatusBar(): HtmlString
    {
        $s      = AutopilotSetting::current();
        $status = $s->is_enabled ? '🟢 Автопилот включён' : '🔴 Автопилот выключен';

        $lastRun = DB::table('autopilot_runs')
            ->where('type', 'cycle')
            ->orderByDesc('id')
            ->first(['status', 'completed_at', 'pages_analyzed', 'opportunities_found', 'pages_optimized', 'pages_published', 'ai_cost_usd', 'error_message', 'metadata']);

        if ($lastRun) {
            $runStatus  = match ($lastRun->status) {
                'completed' => '✓',
                'failed'    => '✗ Ошибка',
                'running'   => '⏳ Выполняется',
                default     => $lastRun->status,
            };
            $dt         = $lastRun->completed_at ? substr($lastRun->completed_at, 0, 16) : '—';
            $analyzed   = (int) ($lastRun->pages_analyzed ?? 0);
            $opps       = (int) ($lastRun->opportunities_found ?? 0);
            $optim      = (int) ($lastRun->pages_optimized ?? 0);
            $pub        = (int) ($lastRun->pages_published ?? 0);
            $cost       = number_format((float) ($lastRun->ai_cost_usd ?? 0), 4);

            $meta = is_string($lastRun->metadata ?? null) ? json_decode($lastRun->metadata, true) : ($lastRun->metadata ?? []);
            $mapping = $meta['entity_mapping'] ?? null;
            $warnings = $meta['data_warnings'] ?? [];

            $runLine = "{$runStatus} {$dt} | Страниц: {$analyzed} | Возможностей: {$opps} | Оптим.: {$optim} | Опубл.: {$pub} | AI: \${$cost}";

            if ($mapping && ($mapping['mapping_pct'] ?? 100) < 50) {
                $pct = $mapping['mapping_pct'];
                $runLine .= " | ⚠ Привязка URL: {$pct}%";
            }

            if ($lastRun->status === 'failed' && $lastRun->error_message) {
                $errShort = mb_substr(strip_tags($lastRun->error_message), 0, 120);
                $runLine .= " | Причина: {$errShort}";
            } elseif (!empty($warnings)) {
                $runLine .= ' | ' . implode(' | ', array_slice($warnings, 0, 2));
            }
        } else {
            $runLine = 'Автопилот ещё не запускался.';
        }

        $baselineInfo = '';
        if ($s->baseline_date && $s->baseline_stats) {
            $stats     = $s->baseline_stats;
            $lockedOn  = $s->baseline_date->format('d.m.Y');
            $clicks    = (int) ($stats['clicks'] ?? 0);
            $position  = round($stats['position'] ?? 0, 1);
            $baselineInfo = "Базовые данные зафиксированы {$lockedOn}: {$clicks} кл., позиция {$position}";
            if (!empty($stats['period_from']) && !empty($stats['period_to'])) {
                $pFrom = \Carbon\Carbon::parse($stats['period_from'])->format('d.m.Y');
                $pTo   = \Carbon\Carbon::parse($stats['period_to'])->format('d.m.Y');
                $pDays = (int) ($stats['period_days'] ?? 28);
                $baselineInfo .= " (период: {$pFrom} — {$pTo}, {$pDays} дн.)";
            }
            $baselineInfo .= '.';
        }

        $relockBtn = $s->baseline_date
            ? '<button wire:click="relockBaseline" style="background:#374151;color:#fbbf24;border:1px solid #78350f;border-radius:6px;padding:5px 12px;font-size:14px;cursor:pointer;" title="Переопределить базовые данные с текущим периодом GSC">⟳ Базовые данные</button>'
            : '';

        $html = $this->apThemeStyles()
            . '<div class="nb-ap-statusbar">'
            . '<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">'
            . '<span style="font-weight:600;">' . $status . '</span>'
            . '<span class="nb-ap-muted">Запуск в ' . e($s->run_time) . ' UTC</span>'
            . ($baselineInfo ? '<span class="nb-ap-muted" style="font-size:14px;">' . e($baselineInfo) . '</span>' : '')
            . '<button wire:click="runNow" style="background:#1d4ed8;color:white;border:none;border-radius:6px;padding:5px 12px;font-size:14px;cursor:pointer;" title="Боевой запуск (требует включённый автопилот)">▶ Запустить сейчас</button>'
            . '<button wire:click="dryRun" style="background:#374151;color:#d1d5db;border:1px solid #4b5563;border-radius:6px;padding:5px 12px;font-size:14px;cursor:pointer;" title="Только анализ — без AI-запросов и публикаций">🔍 Предварительный анализ</button>'
            . $relockBtn
            . '</div>'
            . '<div class="nb-ap-muted" style="margin-top:8px;font-size:14px;line-height:1.5;">' . e($runLine) . '</div>'
            . '</div>';

        return new HtmlString($html);
    }

    private function renderChangesTable(): HtmlString
    {
        try {
            $rows = DB::table('autopilot_optimizations as ao')
                ->leftJoin('products as p', fn ($j) => $j->on('p.sku', '=', 'ao.entity_id')->where('ao.entity_type', 'product'))
                ->leftJoin('kaspi_categories as kc', fn ($j) => $j->on('kc.id', '=', 'ao.entity_id')->where('ao.entity_type', 'category'))
                ->orderByDesc('ao.created_at')
                ->limit(100)
                ->select(
                    'ao.id', 'ao.entity_type', 'ao.entity_id', 'ao.scenario',
                    'ao.ai_model', 'ao.ai_model_role', 'ao.ai_cost_usd',
                    'ao.status', 'ao.optimization_reason', 'ao.published_at', 'ao.created_at',
                    DB::raw("COALESCE(p.name, kc.name, ao.entity_id) as entity_name")
                )
                ->get();
        } catch (\Throwable) {
            $rows = collect();
        }

        if ($rows->isEmpty()) {
            return new HtmlString($this->apThemeStyles() . '<p class="nb-ap-muted" style="padding:16px;">Автопилот ещё не произвёл изменений.</p>');
        }

        $scenarioMap = [
            'low_ctr'         => 'Низкий CTR',
            'position_growth' => 'Рост позиций',
            'keyword_gap'     => 'Запросы',
            'performance_drop'=> 'Спад',
        ];

        $statusColors = [
            'published'  => ['bg' => '#14532d', 'text' => '#86efac', 'label' => 'Опубликовано'],
            'rejected'   => ['bg' => '#7f1d1d', 'text' => '#fca5a5', 'label' => 'Отклонено'],
            'validating' => ['bg' => '#1e3a5f', 'text' => '#93c5fd', 'label' => 'Валидация'],
            'pending'    => ['bg' => '#374151', 'text' => '#d1d5db', 'label' => 'Ожидание'],
        ];

        $th = fn (string $label) => "<th class='nb-ap-th'>{$label}</th>";

        $thead = '<thead><tr>'
            . $th('Дата') . $th('Сущность') . $th('Сценарий') . $th('AI модель') . $th('Статус') . $th('Стоимость')
            . '</tr></thead>';

        $tbody = '<tbody>';
        foreach ($rows as $row) {
            $sc    = $scenarioMap[$row->scenario] ?? $row->scenario;
            $st    = $statusColors[$row->status] ?? ['bg' => '#374151', 'text' => '#d1d5db', 'label' => $row->status];
            $badge = "<span style='background:{$st['bg']};color:{$st['text']};border-radius:4px;padding:2px 7px;font-size:14px;'>{$st['label']}</span>";
            $model = e($row->ai_model) . ($row->ai_model_role === 'quality' ? ' ★' : '');
            $date  = $row->published_at ? substr($row->published_at, 0, 10) : substr($row->created_at, 0, 10);
            $tbody .= '<tr class="nb-ap-tr">'
                . "<td class='nb-ap-cell nb-ap-muted'>{$date}</td>"
                . "<td class='nb-ap-cell'>" . e(mb_substr($row->entity_name, 0, 40)) . "<br><span class='nb-ap-muted' style='font-size:14px;'>{$row->entity_type}:{$row->entity_id}</span></td>"
                . "<td class='nb-ap-cell'>{$sc}</td>"
                . "<td class='nb-ap-cell nb-ap-muted' style='font-size:14px;'>{$model}</td>"
                . "<td style='padding:8px 12px;'>{$badge}</td>"
                . "<td class='nb-ap-cell nb-ap-muted'>\$" . number_format((float) $row->ai_cost_usd, 4) . '</td>'
                . '</tr>';
        }
        $tbody .= '</tbody>';

        return new HtmlString(
            $this->apThemeStyles()
            . '<div style="overflow-x:auto;">'
            . '<table style="width:100%;border-collapse:collapse;font-family:monospace;">'
            . $thead . $tbody
            . '</table></div>'
        );
    }

    private function renderMonitoringTable(): HtmlString
    {
        try {
            $rows = DB::table('autopilot_monitoring as am')
                ->join('autopilot_optimizations as ao', 'ao.id', '=', 'am.optimization_id')
                ->leftJoin('products as p', fn ($j) => $j->on('p.sku', '=', 'am.entity_id')->where('am.entity_type', 'product'))
                ->leftJoin('kaspi_categories as kc', fn ($j) => $j->on('kc.id', '=', 'am.entity_id')->where('am.entity_type', 'category'))
                ->orderByDesc('am.created_at')
                ->limit(80)
                ->select(
                    'am.id', 'am.entity_type', 'am.entity_id', 'am.status',
                    'am.baseline_clicks', 'am.baseline_impressions', 'am.baseline_position',
                    'am.cp14_clicks', 'am.cp28_clicks', 'am.cp56_clicks', 'am.cp14_impressions','am.cp28_impressions','am.cp56_impressions',
                    'am.status_updated_at', 'ao.published_at',
                    DB::raw("COALESCE(p.name, kc.name, am.entity_id) as entity_name")
                )
                ->get();
        } catch (\Throwable) {
            $rows = collect();
        }

        if ($rows->isEmpty()) {
            return new HtmlString($this->apThemeStyles() . '<p class="nb-ap-muted" style="padding:16px;">Нет страниц на мониторинге.</p>');
        }

        $statusColors = [
            'monitoring'       => ['bg' => '#1e3a5f', 'text' => '#93c5fd', 'label' => 'На контроле'],
            'positive'         => ['bg' => '#14532d', 'text' => '#86efac', 'label' => 'Положительная'],
            'neutral'          => ['bg' => '#374151', 'text' => '#d1d5db', 'label' => 'Нейтральная'],
            'negative'         => ['bg' => '#7f1d1d', 'text' => '#fca5a5', 'label' => 'Отрицательная'],
            'insufficient_data'=> ['bg' => '#451a03', 'text' => '#fcd34d', 'label' => 'Нет данных'],
            'interrupted'      => ['bg' => '#374151', 'text' => '#6b7280', 'label' => 'Прервано'],
        ];

        $th = fn ($l) => "<th class='nb-ap-th'>{$l}</th>";

        $thead = '<thead><tr>'
            . $th('Страница') . $th('Базовые клики') . $th('14 дн. · предварительно') . $th('28 дн. · основная') . $th('56 дн. · долгосрочная') . $th('Статус')
            . '</tr></thead>';

        $tbody = '<tbody>';
        foreach ($rows as $row) {
            $st    = $statusColors[$row->status] ?? ['bg' => '#374151', 'text' => '#d1d5db', 'label' => $row->status];
            $badge = "<span style='background:{$st['bg']};color:{$st['text']};border-radius:4px;padding:2px 7px;font-size:14px;'>{$st['label']}</span>";

            $delta = function (?int $cp, float $base, ?int $impressions) use ($row): string {
                if ($cp === null || $impressions<5 || $base<1 || $row->baseline_impressions<5) return 'Недостаточно данных';
                if ($base === 0)  return (string) $cp;
                $pct = round(($cp - $base) / $base * 100);
                $col = $pct >= 0 ? '#86efac' : '#fca5a5';
                $sign = $pct >= 0 ? '+' : '';
                return "<span style='color:{$col}'>{$cp} ({$sign}{$pct}%)</span>";
            };

            $tbody .= '<tr class="nb-ap-tr">'
                . "<td class='nb-ap-cell'>" . e(mb_substr($row->entity_name, 0, 35)) . "</td>"
                . "<td class='nb-ap-cell nb-ap-muted'>{$row->baseline_clicks}</td>"
                . "<td class='nb-ap-cell'>" . $delta($row->cp14_clicks, $row->baseline_clicks*14/28,$row->cp14_impressions) . "</td>"
                . "<td class='nb-ap-cell'>" . $delta($row->cp28_clicks, $row->baseline_clicks*28/28,$row->cp28_impressions) . "</td>"
                . "<td class='nb-ap-cell'>" . $delta($row->cp56_clicks, $row->baseline_clicks*28/28,$row->cp56_impressions) . "</td>"
                . "<td style='padding:8px 12px;'>{$badge}</td>"
                . '</tr>';
        }
        $tbody .= '</tbody>';

        return new HtmlString(
            $this->apThemeStyles()
            . '<div style="overflow-x:auto;">'
            . '<table style="width:100%;border-collapse:collapse;">'
            . $thead . $tbody
            . '</table></div>'
        );
    }

    private function renderReportsControls(): HtmlString
    {
        $html = $this->apThemeStyles()
            . '<div style="display:flex;gap:12px;align-items:flex-end;margin-bottom:12px;">'
            . '<div><label class="nb-ap-muted" style="font-size:14px;">Период от</label><br>'
            . '<input type="date" wire:model="report_from" class="nb-ap-input"></div>'
            . '<div><label class="nb-ap-muted" style="font-size:14px;">Период до</label><br>'
            . '<input type="date" wire:model="report_to" class="nb-ap-input"></div>'
            . '<button wire:click="generateReport" style="background:#7c3aed;color:white;border:none;border-radius:6px;padding:8px 16px;font-size:14px;cursor:pointer;">Сформировать ZIP-отчёт</button>'
            . '</div>';
        return new HtmlString($html);
    }

    private function renderReportsTable(): HtmlString
    {
        try {
            $reports = AutopilotReport::orderByDesc('created_at')->limit(20)->get();
        } catch (\Throwable) {
            $reports = collect();
        }

        if ($reports->isEmpty()) {
            return new HtmlString('<p style="color:#6b7280;padding:12px 0;">Отчёты не сформированы. Используйте кнопку выше.</p>');
        }

        $statusColors = [
            'ready'      => ['bg' => '#dcfce7', 'text' => '#15803d', 'label' => 'Готов'],
            'generating' => ['bg' => '#dbeafe', 'text' => '#1d4ed8', 'label' => 'Генерация'],
            'failed'     => ['bg' => '#fee2e2', 'text' => '#dc2626', 'label' => 'Ошибка'],
        ];

        $th = fn ($l) => "<th style='padding:8px 12px;text-align:left;font-size:14px;text-transform:uppercase;color:#374151;border-bottom:2px solid #e5e7eb;background:#f9fafb;'>{$l}</th>";

        $thead = '<thead><tr>' . $th('Период') . $th('Статус') . $th('Размер') . $th('Дата') . $th('Скачать / Ошибка') . '</tr></thead>';

        $tbody = '<tbody>';
        foreach ($reports as $r) {
            $st    = $statusColors[$r->status] ?? ['bg' => '#f3f4f6', 'text' => '#374151', 'label' => $r->status];
            $badge = "<span style='display:inline-block;background:{$st['bg']};color:{$st['text']};border-radius:9999px;padding:2px 8px;font-size:14px;font-weight:600;'>{$st['label']}</span>";
            $size  = $r->file_size ? number_format($r->file_size / 1024, 1) . ' KB' : '—';
            $date  = substr($r->created_at ?? '', 0, 10);
            $period= e($r->period_from) . ' — ' . e($r->period_to);

            $action = '';
            if ($r->status === 'ready' && $r->file_path && !$r->file_deleted_at) {
                $url    = route('admin.reports.download', $r->id);
                $action = "<a href='" . e($url) . "' style='color:#2563eb;text-decoration:none;font-size:14px;font-weight:500;'>⬇ Скачать ZIP</a>";
            } elseif ($r->status === 'ready' && $r->file_deleted_at) {
                $deletedDate = $r->file_deleted_at->format('d.m.Y');
                $action = "<span style='color:#667085;font-size:14px;'>Удалён {$deletedDate}</span>";
            } elseif ($r->status === 'failed' && $r->error_message) {
                $msg = mb_substr($r->error_message, 0, 200);
                $msg = preg_replace('#[A-Za-z]:\\\\[^\s]+#', '[path]', $msg);
                $msg = preg_replace('#/[a-z][a-z0-9/._-]*/[a-z][a-z0-9/._-]*\.php(:\d+)?#i', '[file]', $msg);
                $action = "<span style='color:#dc2626;font-size:14px;'>" . e($msg) . '</span>';
            }

            $tbody .= "<tr style='border-bottom:1px solid #f3f4f6;'>"
                . "<td style='padding:8px 12px;font-size:14px;color:#111827;'>{$period}</td>"
                . "<td style='padding:8px 12px;'>{$badge}</td>"
                . "<td style='padding:8px 12px;font-size:14px;color:#6b7280;'>{$size}</td>"
                . "<td style='padding:8px 12px;font-size:14px;color:#6b7280;'>{$date}</td>"
                . "<td style='padding:8px 12px;'>{$action}</td>"
                . '</tr>';
        }
        $tbody .= '</tbody>';

        return new HtmlString(
            '<div style="overflow-x:auto;border:1px solid #e5e7eb;border-radius:8px;">'
            . '<table style="width:100%;border-collapse:collapse;">'
            . $thead . $tbody
            . '</table></div>'
        );
    }
}
