<?php

namespace App\Filament\Resources\CategoryResource\Pages;

use App\Filament\Resources\CategoryResource;
use App\Jobs\GenerateCategorySeoJob;
use App\Models\SeoGenerationBatch;
use App\Services\Seo\SeoGenerationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;

class ListCategories extends ListRecords
{
    protected static string $resource = CategoryResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('publish_all_drafts')
                ->label('Опубликовать все проверенные черновики')
                ->icon('heroicon-o-cloud-arrow-up')
                ->color('success')
                ->modalHeading('Опубликовать все проверенные черновики?')
                ->modalDescription(function () {
                    $draftCount = DB::table('kaspi_category_overrides')
                        ->whereNotNull('draft_seo_title')->where('draft_seo_title', '!=', '')
                        ->count();
                    $blockingCount = DB::table('kaspi_category_overrides')
                        ->whereNotNull('draft_seo_title')->where('draft_seo_title', '!=', '')
                        ->where('has_blocking_warnings', true)
                        ->count();
                    $publishable = $draftCount - $blockingCount;
                    return "Черновиков: {$draftCount}. С блокирующими предупреждениями (пропустим): {$blockingCount}. Будет опубликовано: {$publishable}.";
                })
                ->modalSubmitActionLabel('Опубликовать')
                ->action(function (): void {
                    $drafts = DB::table('kaspi_category_overrides')
                        ->whereNotNull('draft_seo_title')->where('draft_seo_title', '!=', '')
                        ->where('has_blocking_warnings', false)
                        ->pluck('category_id');

                    if ($drafts->isEmpty()) {
                        Notification::make()
                            ->title('Нет черновиков для публикации')
                            ->body('Не найдено проверенных черновиков без блокирующих предупреждений.')
                            ->warning()
                            ->send();
                        return;
                    }

                    $service = app(SeoGenerationService::class);
                    $published = 0;
                    $failed = 0;

                    foreach ($drafts as $categoryId) {
                        try {
                            $service->publishCategoryDraft($categoryId);
                            $published++;
                        } catch (\Throwable) {
                            $failed++;
                        }
                    }

                    Notification::make()
                        ->title("Опубликовано: {$published} категорий" . ($failed ? ", ошибок: {$failed}" : ''))
                        ->color($failed > 0 ? 'warning' : 'success')
                        ->send();
                }),

            Action::make('mass_generate_seo')
                ->label('Генерировать SEO категорий')
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->form([
                    Radio::make('mode')
                        ->label('Категории для генерации')
                        ->options([
                            'without_seo'      => 'Только без SEO (рекомендуется)',
                            'partial_seo'      => 'Частичное SEO (отсутствует title/desc/h1)',
                            'with_draft'       => 'С неопубликованным черновиком',
                            'with_subcategories' => 'Включая подкатегории (рекурсивно)',
                            'regenerate_all'   => 'Перегенерировать всё (overwrite)',
                        ])
                        ->default('without_seo')
                        ->required(),

                    Toggle::make('pilot_mode')
                        ->label('Пилотный режим (первые 5 категорий, затем пауза)')
                        ->default(true)
                        ->helperText('Рекомендуется при первом запуске — позволяет проверить качество перед запуском всех категорий.'),
                ])
                ->modalHeading('Массовая генерация SEO для категорий')
                ->modalDescription('Задание будет поставлено в очередь. Прогресс — в разделе «SEO Задания».')
                ->modalSubmitActionLabel('Запустить генерацию')
                ->action(function (array $data): void {
                    $mode      = $data['mode'];
                    $pilot     = (bool) ($data['pilot_mode'] ?? true);

                    // Build the category ID list based on selected mode
                    $query = DB::table('kaspi_categories as kc');

                    $categoryIds = match($mode) {
                        'without_seo' => $query
                            ->leftJoin('kaspi_category_overrides as kco', 'kco.category_id', '=', 'kc.id')
                            ->where(fn ($q) =>
                                $q->whereNull('kco.seo_title')
                                  ->orWhere('kco.seo_title', '')
                            )
                            ->pluck('kc.id')
                            ->toArray(),

                        'partial_seo' => $query
                            ->leftJoin('kaspi_category_overrides as kco', 'kco.category_id', '=', 'kc.id')
                            ->where(fn ($q) =>
                                $q->whereNull('kco.seo_title')->orWhere('kco.seo_title', '')
                                  ->orWhereNull('kco.meta_description')->orWhere('kco.meta_description', '')
                                  ->orWhereNull('kco.h1')->orWhere('kco.h1', '')
                            )
                            ->pluck('kc.id')
                            ->toArray(),

                        'with_draft' => $query
                            ->join('kaspi_category_overrides as kco', 'kco.category_id', '=', 'kc.id')
                            ->whereNotNull('kco.draft_seo_title')
                            ->where('kco.draft_seo_title', '!=', '')
                            ->pluck('kc.id')
                            ->toArray(),

                        'with_subcategories', 'regenerate_all' => $query
                            ->pluck('kc.id')
                            ->toArray(),
                    };

                    if (empty($categoryIds)) {
                        Notification::make()
                            ->title('Нет категорий для генерации')
                            ->body('По выбранному критерию не найдено категорий.')
                            ->warning()
                            ->send();
                        return;
                    }

                    $overwrite = $mode === 'regenerate_all';

                    $batch = SeoGenerationBatch::create([
                        'type'               => 'category',
                        'status'             => 'pending',
                        'total_items'        => count($categoryIds),
                        'pilot_limit'        => $pilot ? 5 : null,
                        'filter_description' => "Режим={$mode}, категорий=" . count($categoryIds),
                        'started_by'         => auth()->user()?->email ?? 'admin',
                        'started_at'         => now(),
                    ]);

                    foreach ($categoryIds as $id) {
                        GenerateCategorySeoJob::dispatch($id, $overwrite, $batch->id)
                            ->onQueue('default');
                    }

                    $batch->update(['status' => 'running']);

                    Notification::make()
                        ->title('Генерация SEO запущена')
                        ->body(count($categoryIds) . ' категорий поставлено в очередь. Задание #' . $batch->id . ($pilot ? ' (пилотный режим: 5 категорий)' : '') . '.')
                        ->success()
                        ->send();
                }),
        ];
    }
}
