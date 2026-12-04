<?php

namespace App\Filament\Resources\SeoProductResource\Pages;

use App\Filament\Resources\SeoProductResource;
use App\Jobs\GenerateProductSeoJob;
use App\Models\AiUsageLog;
use App\Models\ProductSeoOverride;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\SeoGenerationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class ListSeoProducts extends ListRecords
{
    protected static string $resource = SeoProductResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        $counts = $this->scopeCounts();

        return [
            // ── Mass generation ───────────────────────────────────────────────
            Action::make('mass_generate')
                ->label('Массовая генерация')
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->form([
                    Select::make('scope')
                        ->label('Категория товаров')
                        ->options([
                            'missing'    => "Без SEO ({$counts['missing']} товаров)",
                            'incomplete' => "Неполное SEO ({$counts['incomplete']} товаров)",
                            'ai_draft'   => "AI-черновики — повтор ({$counts['ai_draft']} товаров)",
                            'all_active' => "Все активные ({$counts['all_active']} товаров)",
                        ])
                        ->default('missing')
                        ->required(),

                    Toggle::make('overwrite_published')
                        ->label('Включить опубликованные')
                        ->helperText('По умолчанию товары с полным опубликованным SEO пропускаются.')
                        ->default(false),

                    Placeholder::make('cost_note')
                        ->label('Оценка стоимости')
                        ->content(new HtmlString(
                            '<span class="text-sm text-gray-500">'
                            . 'gpt-4o-mini ≈ $0.00075/товар · итоговая стоимость зависит от размера данных товара'
                            . '</span>'
                        )),
                ])
                ->modalHeading('Запустить массовую генерацию SEO')
                ->modalDescription('Задания поставятся в очередь. Результаты сохраняются как черновики (или публикуются автоматически при включённом режиме).')
                ->modalSubmitActionLabel('Запустить')
                ->action(function (array $data) {
                    $scope              = $data['scope'] ?? 'missing';
                    $overwritePublished = (bool) ($data['overwrite_published'] ?? false);

                    $skus = $this->skusForScope($scope);

                    if ($skus->isEmpty()) {
                        Notification::make()
                            ->title('Нет товаров для генерации')
                            ->warning()
                            ->send();
                        return;
                    }

                    $scopeLabel = match($scope) {
                        'missing'    => 'Без SEO',
                        'incomplete' => 'Неполное SEO',
                        'ai_draft'   => 'AI-черновики',
                        'all_active' => 'Все активные',
                        default      => $scope,
                    };

                    $estimatedCost = AiUsageLog::estimateCost('gpt-4o-mini', 600, 1200) * count($skus);

                    $batch = SeoGenerationBatch::create([
                        'type'                => 'product',
                        'status'              => 'running',
                        'total_items'         => count($skus),
                        'estimated_cost_usd'  => $estimatedCost,
                        'filter_description'  => $scopeLabel . ' · ' . count($skus) . ' товаров',
                        'started_by'          => auth()->user()?->email,
                        'started_at'          => now(),
                    ]);

                    foreach ($skus as $sku) {
                        GenerateProductSeoJob::dispatch($sku, $overwritePublished, $batch->id);
                    }

                    $autoPublish = false;
                    try {
                        $autoPublish = (bool) \App\Models\SeoAiSetting::current()->auto_publish_on_success;
                    } catch (\Throwable) {}
                    $modeNote = $autoPublish
                        ? ' Автопубликация включена.'
                        : ' Результаты сохраняются как черновики.';

                    Notification::make()
                        ->title('Генерация запущена: ' . count($skus) . ' товаров')
                        ->body("Охват: {$scopeLabel}. Задание #{$batch->id}.{$modeNote} Результаты появятся по мере выполнения очереди.")
                        ->success()
                        ->send();
                }),

            // ── Approve ALL passing (no blocking warnings) across all pages ──
            Action::make('approve_all_clean')
                ->label('Одобрить все проверенные')
                ->icon('heroicon-o-check-badge')
                ->color('info')
                ->requiresConfirmation()
                ->modalHeading('Одобрить все чистые черновики?')
                ->modalDescription('Все черновики без блокирующих предупреждений перейдут в статус «Согласовано». Товары с противоречиями остаются черновиками.')
                ->action(function () {
                    $count = ProductSeoOverride::where('status', 'draft')
                        ->where(fn ($q) => $q->whereNull('has_blocking_warnings')->orWhere('has_blocking_warnings', false))
                        ->update([
                            'status'      => 'approved',
                            'approved_by' => auth()->user()?->email ?? 'auto',
                            'approved_at' => now(),
                        ]);

                    $blocking = ProductSeoOverride::where('status', 'draft')
                        ->where('has_blocking_warnings', true)
                        ->count();

                    $body = "Согласовано: {$count} товаров.";
                    if ($blocking) {
                        $body .= " Пропущено с блокирующими предупреждениями: {$blocking}.";
                    }

                    Notification::make()
                        ->title('Массовое согласование выполнено')
                        ->body($body)
                        ->success()
                        ->send();
                }),

            // ── Publish ALL approved (no blocking warnings) across all pages ─
            Action::make('publish_all_approved')
                ->label('Опубликовать все одобренные')
                ->icon('heroicon-o-globe-alt')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Опубликовать все одобренные?')
                ->modalDescription('Товары со статусом «Согласовано» или «Черновик» без блокирующих предупреждений будут опубликованы. Товары с противоречиями исключаются автоматически.')
                ->action(function () {
                    $seoGen = app(SeoGenerationService::class);

                    $overrides = ProductSeoOverride::whereIn('status', ['approved', 'draft'])
                        ->where(fn ($q) => $q->whereNull('has_blocking_warnings')->orWhere('has_blocking_warnings', false))
                        ->get(['sku', 'seo_title', 'meta_description', 'h1', 'status']);

                    $published = 0;
                    $skipped   = 0;
                    $errors    = [];

                    foreach ($overrides as $override) {
                        if (!$override->isPartial()) {
                            $skipped++;
                            continue;
                        }
                        try {
                            $seoGen->publishSku($override->sku, auth()->user()?->email ?? 'auto');
                            $published++;
                        } catch (\Throwable $e) {
                            $errors[] = $override->sku;
                        }
                    }

                    $blocked = ProductSeoOverride::whereIn('status', ['approved', 'draft'])
                        ->where('has_blocking_warnings', true)
                        ->count();

                    $body = "Опубликовано: {$published}.";
                    if ($blocked) {
                        $body .= " Исключено (противоречия): {$blocked}.";
                    }
                    if ($skipped) {
                        $body .= " Пропущено (нет данных): {$skipped}.";
                    }
                    if ($errors) {
                        $body .= ' Ошибки: ' . implode(', ', array_slice($errors, 0, 5));
                    }

                    Notification::make()
                        ->title($errors ? 'Публикация завершена с ошибками' : 'Массовая публикация выполнена')
                        ->body($body)
                        ->color($errors ? 'warning' : 'success')
                        ->send();
                }),
        ];
    }

    // ─────────────────────────────────────────────────────────────────
    // Scope helpers
    // ─────────────────────────────────────────────────────────────────

    private function scopeCounts(): array
    {
        try {
            return [
                'missing'    => $this->skusForScope('missing')->count(),
                'incomplete' => $this->skusForScope('incomplete')->count(),
                'ai_draft'   => $this->skusForScope('ai_draft')->count(),
                'all_active' => $this->skusForScope('all_active')->count(),
            ];
        } catch (\Throwable) {
            return ['missing' => 0, 'incomplete' => 0, 'ai_draft' => 0, 'all_active' => 0];
        }
    }

    private function skusForScope(string $scope): \Illuminate\Support\Collection
    {
        return match($scope) {
            'missing' => DB::table('products as p')
                ->leftJoin('product_seo_overrides as s', 's.sku', '=', 'p.sku')
                ->where('p.present', 1)
                ->whereNull('s.sku')
                ->pluck('p.sku'),

            'incomplete' => DB::table('products as p')
                ->join('product_seo_overrides as s', 's.sku', '=', 'p.sku')
                ->where('p.present', 1)
                ->where(fn ($q) =>
                    $q->whereNull('s.seo_title')->orWhere('s.seo_title', '')
                      ->orWhereNull('s.meta_description')->orWhere('s.meta_description', '')
                      ->orWhereNull('s.h1')->orWhere('s.h1', '')
                )
                ->pluck('p.sku'),

            'ai_draft' => DB::table('products as p')
                ->join('product_seo_overrides as s', 's.sku', '=', 'p.sku')
                ->where('p.present', 1)
                ->where('s.ai_generated', 1)
                ->where('s.status', 'draft')
                ->pluck('p.sku'),

            'all_active' => DB::table('products as p')
                ->where('p.present', 1)
                ->pluck('p.sku'),

            default => collect(),
        };
    }
}
