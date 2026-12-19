<?php

namespace App\Filament\Pages;

use App\Jobs\RunTechnicalSeoAuditJob;
use App\Models\TechnicalSeoAudit;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\HtmlString;

class TechnicalSeoAuditPage extends Page
{
    protected static \BackedEnum|string|null $navigationIcon  = 'heroicon-o-shield-check';
    protected static ?string                 $navigationLabel = 'Технический SEO';
    protected static ?int                    $navigationSort  = 50;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getTitle(): string { return 'Технический SEO-аудит'; }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('run_audit')
                ->label('Запустить аудит')
                ->icon('heroicon-o-play')
                ->color('primary')
                ->action(function (): void {
                    RunTechnicalSeoAuditJob::dispatch(false)->onQueue('default');
                    Notification::make()
                        ->title('Аудит запущен')
                        ->body('Результаты появятся через несколько секунд. Обновите страницу.')
                        ->success()->send();
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        $latest = TechnicalSeoAudit::latest();

        return $schema->components([
            Section::make('Последний технический аудит')
                ->schema([
                    \Filament\Forms\Components\Placeholder::make('audit_summary')
                        ->hiddenLabel()
                        ->content(fn () => $this->renderAuditSummary($latest))
                        ->columnSpanFull(),
                ]),

            Section::make('Результаты проверок')
                ->schema([
                    \Filament\Forms\Components\Placeholder::make('audit_results')
                        ->hiddenLabel()
                        ->content(fn () => $this->renderAuditResults($latest))
                        ->columnSpanFull(),
                ]),

            Section::make('История аудитов')
                ->collapsible()->collapsed()
                ->schema([
                    \Filament\Forms\Components\Placeholder::make('audit_history')
                        ->hiddenLabel()
                        ->content(fn () => $this->renderAuditHistory())
                        ->columnSpanFull(),
                ]),
        ]);
    }

    private function renderAuditSummary(?TechnicalSeoAudit $audit): HtmlString
    {
        if (!$audit) {
            return new HtmlString(
                '<div style="padding:16px;background:#1f2937;border-radius:8px;">'
                . '<p style="color:#9ca3af;">Аудит ещё не запускался. Нажмите «Запустить аудит».</p>'
                . '</div>'
            );
        }

        $summary  = $audit->summary ?? [];
        $passed   = (int) ($summary['passed'] ?? $audit->checks_passed);
        $warned   = (int) ($summary['warned'] ?? $audit->checks_warned);
        $failed   = (int) ($summary['failed'] ?? $audit->checks_failed);
        $total    = (int) ($summary['total']  ?? ($passed + $warned + $failed));
        $dt       = $audit->completed_at?->format('d.m.Y H:i') ?? '—';
        $auto     = $audit->is_auto ? ' (авто)' : ' (вручную)';
        $status   = $audit->status;
        $statusColor = match($status) {
            'completed' => '#22c55e',
            'failed'    => '#ef4444',
            'running'   => '#3b82f6',
            default     => '#9ca3af',
        };

        $html = '<div style="display:flex;gap:16px;flex-wrap:wrap;padding:8px 0;">';
        foreach ([
            ['Проверено', $total, '#6b7280'],
            ['Пройдено', $passed, '#22c55e'],
            ['Предупреждений', $warned, '#f59e0b'],
            ['Ошибок', $failed, '#ef4444'],
        ] as [$label, $val, $color]) {
            $html .= '<div style="background:#1f2937;border-radius:8px;padding:12px 20px;min-width:120px;">'
                . '<div style="font-size:11px;color:#9ca3af;">' . e($label) . '</div>'
                . '<div style="font-size:28px;font-weight:700;color:' . $color . ';">' . e($val) . '</div>'
                . '</div>';
        }
        $html .= '</div>';
        $html .= '<p style="font-size:12px;color:#9ca3af;margin-top:4px;">'
            . 'Статус: <span style="color:' . $statusColor . ';">' . e($status) . '</span> · '
            . e($dt . $auto) . '</p>';

        if ($audit->status === 'failed' && $audit->error_message) {
            $html .= '<p style="color:#ef4444;font-size:12px;">Ошибка: ' . e($audit->error_message) . '</p>';
        }

        return new HtmlString($html);
    }

    private function renderAuditResults(?TechnicalSeoAudit $audit): HtmlString
    {
        if (!$audit || empty($audit->results)) {
            return new HtmlString('<span style="color:#9ca3af;font-size:13px;">Нет данных.</span>');
        }

        $icons = ['pass' => '✓', 'warn' => '⚠', 'fail' => '✗'];
        $colors = ['pass' => '#22c55e', 'warn' => '#f59e0b', 'fail' => '#ef4444'];

        $rows = '';
        foreach ($audit->results as $check) {
            $status = $check['status'] ?? 'warn';
            $icon   = $icons[$status]  ?? '?';
            $color  = $colors[$status] ?? '#9ca3af';
            $url    = $check['url'] ?? '';
            $rows  .= '<tr style="border-bottom:1px solid #374151;">'
                . '<td style="padding:8px;color:' . $color . ';font-weight:600;white-space:nowrap;">'
                .   $icon . ' ' . strtoupper($status)
                . '</td>'
                . '<td style="padding:8px;font-size:13px;font-family:monospace;color:#d1d5db;">'
                .   e($check['id'] ?? '')
                . '</td>'
                . '<td style="padding:8px;font-size:13px;color:#e5e7eb;">'
                .   e($check['message'] ?? '')
                . '</td>'
                . '<td style="padding:8px;font-size:11px;color:#6b7280;">'
                .   ($url ? '<a href="' . e($url) . '" target="_blank" style="color:#60a5fa;">' . e(parse_url($url, PHP_URL_PATH) ?: $url) . '</a>' : '')
                . '</td>'
                . '</tr>';
        }

        return new HtmlString(
            '<table style="width:100%;border-collapse:collapse;font-size:13px;">'
            . '<thead><tr>'
            .   '<th style="text-align:left;padding:8px;color:#6b7280;">Статус</th>'
            .   '<th style="text-align:left;padding:8px;color:#6b7280;">Проверка</th>'
            .   '<th style="text-align:left;padding:8px;color:#6b7280;">Описание</th>'
            .   '<th style="text-align:left;padding:8px;color:#6b7280;">URL</th>'
            . '</tr></thead>'
            . '<tbody>' . $rows . '</tbody>'
            . '</table>'
        );
    }

    private function renderAuditHistory(): HtmlString
    {
        $audits = TechnicalSeoAudit::orderByDesc('id')->limit(10)->get();

        if ($audits->isEmpty()) {
            return new HtmlString('<span style="color:#9ca3af;font-size:13px;">История пуста.</span>');
        }

        $rows = '';
        foreach ($audits as $a) {
            $colors = ['completed' => '#22c55e', 'failed' => '#ef4444', 'running' => '#3b82f6'];
            $color  = $colors[$a->status] ?? '#9ca3af';
            $rows  .= '<tr style="border-bottom:1px solid #374151;">'
                . '<td style="padding:6px 8px;font-size:12px;color:#9ca3af;">' . e($a->id) . '</td>'
                . '<td style="padding:6px 8px;font-size:12px;color:' . $color . ';">' . e($a->status) . '</td>'
                . '<td style="padding:6px 8px;font-size:12px;">'
                .   e(($a->completed_at ?? $a->started_at)?->format('d.m.Y H:i') ?? '—')
                . '</td>'
                . '<td style="padding:6px 8px;font-size:12px;color:#22c55e;">' . e($a->checks_passed) . '</td>'
                . '<td style="padding:6px 8px;font-size:12px;color:#f59e0b;">' . e($a->checks_warned) . '</td>'
                . '<td style="padding:6px 8px;font-size:12px;color:#ef4444;">' . e($a->checks_failed) . '</td>'
                . '</tr>';
        }

        return new HtmlString(
            '<table style="width:100%;border-collapse:collapse;">'
            . '<thead><tr>'
            .   '<th style="text-align:left;padding:6px 8px;color:#6b7280;font-size:12px;">#</th>'
            .   '<th style="text-align:left;padding:6px 8px;color:#6b7280;font-size:12px;">Статус</th>'
            .   '<th style="text-align:left;padding:6px 8px;color:#6b7280;font-size:12px;">Дата</th>'
            .   '<th style="text-align:left;padding:6px 8px;color:#6b7280;font-size:12px;">✓</th>'
            .   '<th style="text-align:left;padding:6px 8px;color:#6b7280;font-size:12px;">⚠</th>'
            .   '<th style="text-align:left;padding:6px 8px;color:#6b7280;font-size:12px;">✗</th>'
            . '</tr></thead>'
            . '<tbody>' . $rows . '</tbody>'
            . '</table>'
        );
    }
}
