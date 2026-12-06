<?php

namespace App\Filament\Resources\CategoryResource\Pages;

use App\Filament\Resources\CategoryResource;
use App\Models\KaspiCategoryOverride;
use App\Services\Seo\SeoGenerationService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;

class EditCategory extends EditRecord
{
    protected static string $resource = CategoryResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $override = KaspiCategoryOverride::find($data['id']);

        if ($override) {
            $data['display_name']         = $override->display_name;
            $data['display_order']        = $override->display_order;
            $data['seo_title']            = $override->seo_title;
            $data['meta_description']     = $override->meta_description;
            $data['h1']                   = $override->h1;
            $data['seo_text']             = $override->seo_text;
            $data['custom_image']         = $override->custom_image;
            // Draft fields (read-only display only)
            $data['draft_seo_title']        = $override->draft_seo_title;
            $data['draft_meta_description'] = $override->draft_meta_description;
            $data['draft_h1']               = $override->draft_h1;
            $data['draft_seo_text']         = $override->draft_seo_text;
        }

        return $data;
    }

    protected function handleRecordUpdate(
        \Illuminate\Database\Eloquent\Model $record,
        array $data
    ): \Illuminate\Database\Eloquent\Model {
        KaspiCategoryOverride::updateOrCreate(
            ['category_id' => $record->id],
            [
                'display_name'     => $data['display_name']     ?? null,
                'display_order'    => isset($data['display_order']) && $data['display_order'] !== ''
                                        ? (int) $data['display_order']
                                        : null,
                'seo_title'        => $data['seo_title']        ?? null,
                'meta_description' => $data['meta_description'] ?? null,
                'h1'               => $data['h1']               ?? null,
                'seo_text'         => $data['seo_text']         ?? null,
                'custom_image'     => $data['custom_image']     ?? null,
            ]
        );

        return $record;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generate_seo')
                ->label('Сгенерировать SEO')
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading('Сгенерировать SEO для категории?')
                ->modalDescription('AI создаст черновик SEO. Текущее опубликованное SEO не изменится до нажатия «Опубликовать черновик».')
                ->action(function () {
                    try {
                        $service = app(SeoGenerationService::class);
                        $service->generateForCategory($this->record->id);
                        $this->record->refresh();
                        $this->fillForm();
                        Notification::make()
                            ->title('AI-черновик создан')
                            ->body('Проверьте раздел «AI Черновик SEO» и нажмите «Опубликовать черновик SEO».')
                            ->success()
                            ->send();
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Ошибка генерации SEO')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('publish_draft')
                ->label('Опубликовать черновик SEO')
                ->icon('heroicon-o-cloud-arrow-up')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Опубликовать AI-черновик SEO?')
                ->modalDescription('Черновик заменит текущее SEO категории на сайте. Действие необратимо без повторной генерации.')
                ->action(function () {
                    try {
                        $service = app(SeoGenerationService::class);
                        $service->publishCategoryDraft($this->record->id);
                        $this->record->refresh();
                        $this->fillForm();
                        Notification::make()
                            ->title('SEO категории опубликовано')
                            ->body('Черновик применён к рабочим SEO-полям.')
                            ->success()
                            ->send();
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Ошибка публикации')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                })
                ->visible(fn () => !empty(
                    \Illuminate\Support\Facades\DB::table('kaspi_category_overrides')
                        ->where('category_id', $this->record->id)
                        ->value('draft_seo_title')
                )),
        ];
    }
}
