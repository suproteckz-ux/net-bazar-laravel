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
                ->modalDescription('AI создаст черновик SEO: заголовок, описание, H1 и вводный текст. Результат сохранится и появится в полях ниже — проверьте и при необходимости отредактируйте.')
                ->action(function () {
                    try {
                        $service = app(SeoGenerationService::class);
                        $service->generateForPage($this->record->page_key);
                        $this->fillForm();
                        Notification::make()
                            ->title('SEO страницы сгенерировано')
                            ->body('Данные сохранены. Проверьте поля ниже — при необходимости отредактируйте и сохраните.')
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
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
