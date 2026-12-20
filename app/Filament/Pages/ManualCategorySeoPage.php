<?php

namespace App\Filament\Pages;

use App\Jobs\GenerateManualCategorySeoJob;
use App\Models\AutopilotSetting;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\PrimarySeoPipelineService;
use App\Services\Seo\SeoGenerationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;

class ManualCategorySeoPage extends Page
{
    protected static \BackedEnum|string|null $navigationIcon  = 'heroicon-o-folder-open';
    protected static ?string                 $navigationLabel = 'SEO ручных категорий';
    protected static ?int                    $navigationSort  = 25;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getTitle(): string
    {
        return 'SEO ручных категорий';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('publish_all_drafts')
                ->label('Опубликовать все готовые черновики')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Массовая публикация черновиков SEO')
                ->modalDescription(
                    'Все готовые AI-черновики без блокирующих предупреждений будут опубликованы немедленно. ' .
                    'Платные AI-запросы не выполняются. Черновики с блокирующими ошибками будут пропущены.'
                )
                ->action(function (): void {
                    try {
                        $drafts = DB::table('manual_categories')
                            ->where('is_active', true)
                            ->whereNotNull('draft_seo_title')
                            ->where('draft_seo_title', '!=', '')
                            ->where('seo_status', '!=', 'published')
                            ->select('id', 'name', 'has_blocking_warnings')
                            ->orderBy('id')
                            ->get();

                        if ($drafts->isEmpty()) {
                            Notification::make()
                                ->title('Нет готовых черновиков')
                                ->body('Все категории уже опубликованы или черновики отсутствуют.')
                                ->info()
                                ->send();
                            return;
                        }

                        $service   = app(SeoGenerationService::class);
                        $published = 0;
                        $skipped   = [];

                        foreach ($drafts as $cat) {
                            if ($cat->has_blocking_warnings) {
                                $skipped[] = $cat->name . ': блокирующие предупреждения AI';
                                continue;
                            }
                            try {
                                $service->publishManualCategoryDraft((int) $cat->id);
                                Log::info('ManualCategorySeoPage: published draft', [
                                    'category_id' => $cat->id,
                                    'name'        => $cat->name,
                                    'by'          => auth()->user()?->email ?? 'admin',
                                ]);
                                $published++;
                            } catch (\Throwable $e) {
                                $skipped[] = $cat->name . ': ' . $e->getMessage();
                                Log::warning('ManualCategorySeoPage: publish failed', [
                                    'category_id' => $cat->id,
                                    'error'       => $e->getMessage(),
                                ]);
                            }
                        }

                        $body = "Опубликовано: {$published}.";
                        if (!empty($skipped)) {
                            $body .= ' Пропущено: ' . count($skipped) . '.';
                            if (count($skipped) <= 10) {
                                $body .= "\n" . implode("\n", $skipped);
                            }
                        }

                        Notification::make()
                            ->title($published > 0 ? 'Публикация завершена' : 'Ничего не опубликовано')
                            ->body($body)
                            ->color($published > 0 ? 'success' : 'warning')
                            ->send();
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Ошибка публикации')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('generate_missing')
                ->label('Генерировать SEO для категорий без SEO')
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading('Массовая генерация SEO ручных категорий')
                ->modalDescription('Будут поставлены в очередь все активные категории с товарами, у которых нет полного опубликованного SEO. Лимит ограничен настройками автопилота.')
                ->action(function (): void {
                    try {
                        $service = new PrimarySeoPipelineService();
                        $run = $service->runManualCategoryDiscovery(false);
                        if ($run->status === 'failed') {
                            Notification::make()
                                ->title('Ошибка генерации')
                                ->body($run->error_message ?? 'Неизвестная ошибка. Проверьте логи.')
                                ->danger()
                                ->send();
                            return;
                        }
                        Notification::make()
                            ->title('Задания поставлены в очередь')
                            ->body("Найдено: {$run->found}. Поставлено в очередь: {$run->dispatched}.")
                            ->success()
                            ->send();
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Ошибка')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('generate_all_overwrite')
                ->label('Перегенерировать все')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Перегенерировать SEO для всех активных категорий')
                ->modalDescription('Будет перегенерировано SEO для ВСЕХ активных категорий с товарами, включая уже опубликованные. Старые черновики будут заменены.')
                ->action(function (): void {
                    try {
                        $categories = DB::table('manual_categories')
                            ->where('is_active', true)
                            ->pluck('id')
                            ->toArray();

                        $limit      = (int) (AutopilotSetting::current()->daily_primary_limit ?? 500);
                        $toDispatch = min(count($categories), $limit);

                        $batch = SeoGenerationBatch::create([
                            'type'            => 'manual_category_pipeline',
                            'status'          => 'running',
                            'pilot_limit'     => null,
                            'total_items'     => $toDispatch,
                            'success_count'   => 0,
                            'skipped_count'   => 0,
                            'error_count'     => 0,
                            'actual_cost_usd' => 0,
                            'started_by'      => auth()->user()?->email ?? 'manual',
                            'started_at'      => now(),
                        ]);

                        $dispatched = 0;
                        foreach (array_slice($categories, 0, $toDispatch) as $catId) {
                            if (GenerateManualCategorySeoJob::enqueue($catId, true, $batch->id)) {
                                $dispatched++;
                            }
                        }

                        Notification::make()
                            ->title('Перегенерация запущена')
                            ->body("Поставлено в очередь: {$dispatched} категорий.")
                            ->success()
                            ->send();
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Ошибка')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([

            Section::make('Статистика SEO ручных категорий')
                ->schema([
                    Placeholder::make('stats')
                        ->hiddenLabel()
                        ->content(fn () => $this->renderStats())
                        ->columnSpanFull(),
                ]),

            Section::make('Категории по статусу SEO')
                ->schema([
                    Placeholder::make('table')
                        ->hiddenLabel()
                        ->content(fn () => $this->renderTable())
                        ->columnSpanFull(),
                ]),

        ]);
    }

    private function renderStats(): HtmlString
    {
        try {
            $total  = DB::table('manual_categories')->count();
            $active = DB::table('manual_categories')->where('is_active', true)->count();

            // Use is_active=true as the common denominator across all counts (D10/NB-SEO-09).
            // "published" = seo_status='published' (status is authoritative, same as SeoStatsWidget).
            // "noSeo"     = active categories that are neither published nor have a pending draft.
            $published = DB::table('manual_categories')
                ->where('is_active', true)
                ->where('seo_status', 'published')
                ->count();

            $drafts = DB::table('manual_categories')
                ->where('is_active', true)
                ->where('seo_status', 'draft')
                ->whereNotNull('draft_seo_title')->where('draft_seo_title', '!=', '')
                ->count();

            $noSeo = DB::table('manual_categories')
                ->where('is_active', true)
                ->where(fn ($q) => $q->where('seo_status', '!=', 'published')->orWhereNull('seo_status'))
                ->where(fn ($q) => $q->whereNull('draft_seo_title')->orWhere('draft_seo_title', ''))
                ->count();
            $pct   = $active > 0 ? number_format($published / $active * 100, 1) : 0;

            $kpis = [
                ['label' => 'Всего категорий',         'value' => $total,     'color' => '#6b7280'],
                ['label' => 'Активных',                'value' => $active,    'color' => '#3b82f6'],
                ['label' => 'Опубликовано SEO',        'value' => $published, 'color' => '#22c55e'],
                ['label' => 'AI черновики',            'value' => $drafts,    'color' => '#f59e0b'],
                ['label' => 'Без SEO',                 'value' => $noSeo,     'color' => $noSeo > 0 ? '#ef4444' : '#22c55e'],
                ['label' => 'Покрытие (% от активных)','value' => "{$pct}%",  'color' => (float) $pct >= 80 ? '#22c55e' : ($pct >= 50 ? '#f59e0b' : '#ef4444')],
            ];
        } catch (\Throwable) {
            $kpis = [];
        }

        $cards = '';
        foreach ($kpis as $k) {
            $cards .= '<div class="nb-seo-card">'
                . '<div class="nb-seo-label">' . e($k['label']) . '</div>'
                . '<div class="nb-seo-value" style="color:' . $k['color'] . ';">' . e($k['value']) . '</div>'
                . '</div>';
        }

        return new HtmlString(
            $this->themeStyles()
            . '<div style="display:flex;gap:12px;flex-wrap:wrap;">' . $cards . '</div>'
        );
    }

    private function renderTable(): HtmlString
    {
        try {
            $rows = DB::table('manual_categories as mc')
                ->leftJoin('manual_categories as parent', 'parent.id', '=', 'mc.parent_id')
                ->select(
                    'mc.id', 'mc.name', 'mc.slug', 'mc.is_active',
                    'mc.seo_status', 'mc.seo_title', 'mc.seo_description', 'mc.h1',
                    'mc.draft_seo_title', 'mc.has_blocking_warnings',
                    DB::raw('parent.name as parent_name')
                )
                ->orderBy('mc.is_active', 'desc')
                ->orderBy('mc.name')
                ->get();
        } catch (\Throwable) {
            return new HtmlString('<span class="nb-seo-muted">Не удалось загрузить данные.</span>');
        }

        if ($rows->isEmpty()) {
            return new HtmlString('<span class="nb-seo-muted">Ручных категорий нет.</span>');
        }

        $tbody = '';
        foreach ($rows as $row) {
            [$badge, $badgeColor] = $this->statusBadge($row);
            $parentCell = $row->parent_name ? e($row->parent_name) : '<span class="nb-seo-muted">—</span>';
            $activeIcon = $row->is_active ? '✓' : '—';
            $activeColor = $row->is_active ? '#22c55e' : '#6b7280';
            $editUrl = url('/admin/manual-categories/' . $row->id . '/edit');

            $tbody .= '<tr class="nb-seo-row">'
                . '<td class="nb-seo-td"><a href="' . $editUrl . '" class="nb-seo-link">' . e($row->name) . '</a></td>'
                . '<td class="nb-seo-td nb-seo-muted">' . $parentCell . '</td>'
                . '<td class="nb-seo-td" style="color:' . $activeColor . ';text-align:center;">' . $activeIcon . '</td>'
                . '<td class="nb-seo-td"><span style="background:' . $badgeColor . ';color:#fff;border-radius:4px;padding:2px 7px;font-size:11px;">' . $badge . '</span></td>'
                . '<td class="nb-seo-td nb-seo-muted" style="max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' . e(mb_substr($row->seo_title ?? '', 0, 50)) . '</td>'
                . '<td class="nb-seo-td" style="text-align:center;">' . ($row->draft_seo_title ? '<span style="color:#f59e0b;">●</span>' : '<span class="nb-seo-muted">—</span>') . '</td>'
                . '</tr>';
        }

        return new HtmlString(
            $this->themeStyles()
            . '<div style="overflow-x:auto;">'
            . '<table style="width:100%;border-collapse:collapse;font-size:13px;">'
            . '<thead><tr>'
            .   '<th class="nb-seo-th">Категория</th>'
            .   '<th class="nb-seo-th">Родитель</th>'
            .   '<th class="nb-seo-th" style="text-align:center;">Акт.</th>'
            .   '<th class="nb-seo-th">Статус SEO</th>'
            .   '<th class="nb-seo-th">Title</th>'
            .   '<th class="nb-seo-th" style="text-align:center;">Черновик</th>'
            . '</tr></thead>'
            . '<tbody>' . $tbody . '</tbody>'
            . '</table>'
            . '</div>'
        );
    }

    private function statusBadge(object $row): array
    {
        $status = $row->seo_status ?? 'none';
        $hasFull = !empty($row->seo_title) && !empty($row->seo_description) && !empty($row->h1);

        return match (true) {
            $status === 'published' && $hasFull => ['Опубликовано', '#22c55e'],
            $status === 'published'             => ['Опубл. (неполн.)', '#f59e0b'],
            $status === 'draft'                 => ['Черновик', '#f59e0b'],
            default                             => ['Нет SEO', '#6b7280'],
        };
    }

    private function themeStyles(): string
    {
        return '<style>
.nb-seo-card{border-radius:8px;padding:14px 18px;min-width:140px;flex:1;}
.nb-seo-card{background:#f9fafb;border:1px solid #e5e7eb;}
html.dark .nb-seo-card{background:#1f2937;border-color:#374151;}
.nb-seo-label{font-size:11px;margin-bottom:4px;}
.nb-seo-label{color:#6b7280;}
html.dark .nb-seo-label{color:#9ca3af;}
.nb-seo-value{font-size:28px;font-weight:700;}
.nb-seo-muted{color:#6b7280;}
html.dark .nb-seo-muted{color:#9ca3af;}
.nb-seo-th{text-align:left;padding:8px 10px;font-size:11px;text-transform:uppercase;border-bottom-width:1px;}
.nb-seo-th{color:#6b7280;border-bottom-color:#e5e7eb;}
html.dark .nb-seo-th{color:#9ca3af;border-bottom-color:#374151;}
.nb-seo-row{border-bottom-width:1px;}
.nb-seo-row{border-bottom-color:#f3f4f6;}
html.dark .nb-seo-row{border-bottom-color:#1f2937;}
.nb-seo-td{padding:8px 10px;}
.nb-seo-td{color:#111827;}
html.dark .nb-seo-td{color:#e5e7eb;}
.nb-seo-link{color:#3b82f6;text-decoration:none;}
.nb-seo-link:hover{text-decoration:underline;}
</style>';
    }
}
