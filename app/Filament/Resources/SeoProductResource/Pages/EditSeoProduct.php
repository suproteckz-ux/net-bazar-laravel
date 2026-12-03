<?php

namespace App\Filament\Resources\SeoProductResource\Pages;

use App\Filament\Resources\SeoProductResource;
use App\Models\ProductSeoOverride;
use App\Models\SeoRevision;
use App\Services\Seo\SeoGenerationService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditSeoProduct extends EditRecord
{
    protected static string $resource = SeoProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generate_ai')
                ->label('Сгенерировать SEO')
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading('Сгенерировать SEO через AI?')
                ->modalDescription('Результат будет сохранён как черновик. Текущие опубликованные данные не изменятся.')
                ->action(function (SeoGenerationService $seoGen) {
                    try {
                        $override = $seoGen->generateForSku($this->record->sku, false);
                        Notification::make()
                            ->title('SEO сгенерировано (черновик)')
                            ->body('Используемый провайдер: ' . config('seo.ai.provider'))
                            ->success()
                            ->send();
                        $this->redirect($this->getResource()::getUrl('edit', ['record' => $this->record->sku]));
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Ошибка генерации')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('view_public')
                ->label('Открыть страницу')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->url(fn () => $this->record->url_slug
                    ? rtrim(config('netbazar.contact.site_url'), '/') . '/product/' . $this->record->url_slug
                    : null
                )
                ->openUrlInNewTab()
                ->visible(fn () => !empty($this->record->url_slug)),

            Action::make('reset_seo')
                ->label('Сбросить на авто')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->requiresConfirmation()
                ->action(function () {
                    ProductSeoOverride::where('sku', $this->record->sku)->delete();
                    $this->redirect($this->getResource()::getUrl('index'));
                }),
        ];
    }

    protected function afterSave(): void
    {
        // Record revision for each changed SEO field
        $override = $this->record->seoOverride;
        if ($override) {
            foreach (['seo_title', 'meta_description', 'h1'] as $field) {
                if ($override->wasChanged($field)) {
                    SeoRevision::record(
                        entityType: 'product',
                        entityId:   $this->record->sku,
                        field:      $field,
                        oldValue:   $override->getOriginal($field),
                        newValue:   $override->$field,
                        source:     'manual',
                        changedBy:  auth()->user()?->email,
                    );
                }
            }
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
