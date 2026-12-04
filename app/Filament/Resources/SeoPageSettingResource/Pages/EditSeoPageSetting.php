<?php

namespace App\Filament\Resources\SeoPageSettingResource\Pages;

use App\Filament\Resources\SeoPageSettingResource;
use App\Services\Seo\SeoGenerationService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;

class EditSeoPageSetting extends EditRecord
{
    protected static string $resource = SeoPageSettingResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generate_seo')
                ->label('Сгенерировать SEO')
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading('Сгенерировать SEO для страницы?')
                ->modalDescription('AI создаст черновик. Текущее SEO страницы не изменится до нажатия «Опубликовать черновик».')
                ->action(function () {
                    try {
                        $service = app(SeoGenerationService::class);
                        $service->generateForPage($this->record->page_key);
                        $this->record = $this->record->fresh() ?? $this->record;
                        $this->fillForm();
                        Notification::make()
                            ->title('AI-черновик создан')
                            ->body('Проверьте раздел «AI Черновик SEO» и нажмите «Опубликовать черновик».')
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
                ->modalHeading('Опубликовать черновик SEO страницы?')
                ->modalDescription('Черновик заменит текущее SEO на сайте. Текущие значения будут перезаписаны.')
                ->action(function () {
                    try {
                        $service = app(SeoGenerationService::class);
                        $service->publishPageDraft($this->record->page_key);
                        $this->record = $this->record->fresh() ?? $this->record;
                        $this->fillForm();
                        Notification::make()
                            ->title('SEO страницы опубликовано')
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
                ->visible(fn () => !empty($this->record->draft_seo_title)),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
