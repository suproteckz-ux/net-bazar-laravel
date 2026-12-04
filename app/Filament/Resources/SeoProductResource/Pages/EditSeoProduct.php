<?php

namespace App\Filament\Resources\SeoProductResource\Pages;

use App\Filament\Resources\SeoProductResource;
use App\Models\ProductSeoOverride;
use App\Models\SeoRevision;
use App\Services\Seo\SeoGenerationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;

class EditSeoProduct extends EditRecord
{
    protected static string $resource = SeoProductResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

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
                ->action(fn (SeoGenerationService $seoGen) => $this->handleGenerate($seoGen, false))
                ->visible(fn () => empty($this->record->seoOverride)),

            Action::make('regenerate_ai')
                ->label('Перегенерировать')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Перегенерировать SEO?')
                ->modalDescription('Существующий черновик будет заменён новым. Статус сбросится до "Черновик".')
                ->action(fn (SeoGenerationService $seoGen) => $this->handleGenerate($seoGen, true))
                ->visible(fn () => !empty($this->record->seoOverride)),

            Action::make('approve')
                ->label('Согласовать')
                ->icon('heroicon-o-check-badge')
                ->color('info')
                ->requiresConfirmation()
                ->modalHeading('Отправить SEO на согласование?')
                ->modalDescription('Статус изменится с "Черновик" на "Ожидает согласования".')
                ->action(function () {
                    $override = $this->record->fresh()->seoOverride;
                    if (!$override) {
                        Notification::make()->title('Нет SEO для согласования')->warning()->send();
                        return;
                    }
                    if (!$override->isPartial()) {
                        Notification::make()->title('SEO пустое — нечего согласовывать')->warning()->send();
                        return;
                    }
                    $override->update(['status' => 'pending_approval']);
                    Notification::make()->title('Статус: Ожидает согласования')->success()->send();
                    $this->redirect($this->getResource()::getUrl('edit', ['record' => $this->record->sku]));
                })
                ->visible(fn () => $this->record->seoOverride?->status === 'draft'),

            Action::make('publish')
                ->label(fn () => $this->record->seoOverride?->has_blocking_warnings ? '⚠ Опубликовать (есть предупреждения)' : 'Опубликовать')
                ->icon('heroicon-o-globe-alt')
                ->color(fn () => $this->record->seoOverride?->has_blocking_warnings ? 'warning' : 'success')
                ->requiresConfirmation()
                ->modalHeading(fn () => $this->record->seoOverride?->has_blocking_warnings
                    ? 'Публикация с блокирующими предупреждениями'
                    : 'Опубликовать SEO?'
                )
                ->modalDescription(fn () => $this->record->seoOverride?->has_blocking_warnings
                    ? 'AI обнаружил противоречия в данных товара. Опубликованное SEO может содержать неточности. Подтвердите публикацию явно.'
                    : 'SEO данные будут активны на сайте. Действие записывается в историю.'
                )
                ->form(function () {
                    // Explicit confirmation checkbox only when blocking warnings present
                    if (!$this->record->seoOverride?->has_blocking_warnings) {
                        return [];
                    }
                    return [
                        Toggle::make('confirmed')
                            ->label('Я проверил(а) данные товара и подтверждаю публикацию несмотря на обнаруженные противоречия')
                            ->required()
                            ->accepted()
                            ->validationMessages(['accepted' => 'Необходимо подтвердить публикацию.']),
                    ];
                })
                ->action(function (array $data, SeoGenerationService $seoGen) {
                    if ($this->record->seoOverride?->has_blocking_warnings && empty($data['confirmed'])) {
                        Notification::make()->title('Требуется подтверждение')->warning()->send();
                        return;
                    }
                    try {
                        $seoGen->publishSku($this->record->sku, auth()->user()?->email);
                        Notification::make()->title('SEO опубликовано')->success()->send();
                        $this->redirect($this->getResource()::getUrl('edit', ['record' => $this->record->sku]));
                    } catch (\Throwable $e) {
                        Notification::make()->title('Ошибка публикации')->body($e->getMessage())->danger()->send();
                    }
                })
                ->visible(fn () => in_array($this->record->seoOverride?->status, ['draft', 'pending_approval', 'approved'])),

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
                ->label('Сбросить индивидуальное SEO')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('Удалить индивидуальное SEO?')
                ->modalDescription('Товар вернётся к автоматическому SEO на основе названия.')
                ->action(function () {
                    ProductSeoOverride::where('sku', $this->record->sku)->delete();
                    Notification::make()->title('Индивидуальное SEO удалено')->success()->send();
                    $this->redirect($this->getResource()::getUrl('index'));
                })
                ->visible(fn () => !empty($this->record->seoOverride)),

            Action::make('rollback')
                ->label('Восстановить последнюю публикацию')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('Восстановить последнюю публикацию?')
                ->modalDescription('SEO вернётся к значениям на момент последней публикации. Статус сбросится до "Черновик".')
                ->action(function () {
                    $sku = $this->record->sku;

                    $restored = [];
                    foreach (['seo_title', 'meta_description', 'h1'] as $field) {
                        $val = SeoRevision::where('entity_type', 'product')
                            ->where('entity_id', $sku)
                            ->where('field', $field)
                            ->where('status', 'published')
                            ->latest()
                            ->value('new_value');
                        if ($val !== null) {
                            $restored[$field] = $val;
                        }
                    }

                    if (empty($restored)) {
                        Notification::make()
                            ->title('Нет данных для восстановления')
                            ->body('SEO для этого товара ещё ни разу не публиковалось.')
                            ->warning()
                            ->send();
                        return;
                    }

                    $override = $this->record->seoOverride;
                    if (!$override) {
                        Notification::make()->title('Нет SEO для восстановления')->warning()->send();
                        return;
                    }

                    DB::transaction(function () use ($override, $restored, $sku) {
                        $oldValues = [];
                        foreach ($restored as $field => $value) {
                            $oldValues[$field] = $override->$field;
                        }

                        $override->update(array_merge($restored, ['status' => 'draft']));

                        foreach ($restored as $field => $value) {
                            SeoRevision::record(
                                entityType: 'product',
                                entityId:   $sku,
                                field:      $field,
                                oldValue:   $oldValues[$field],
                                newValue:   $value,
                                source:     'rollback',
                                changedBy:  auth()->user()?->email,
                                status:     'draft',
                            );
                        }
                    });

                    Notification::make()
                        ->title('Восстановлено из публикации')
                        ->body('Статус: Черновик. Проверьте и опубликуйте заново.')
                        ->success()
                        ->send();

                    $this->redirect($this->getResource()::getUrl('edit', ['record' => $sku]));
                })
                ->visible(fn () => !empty($this->record->seoOverride)),
        ];
    }

    protected function handleGenerate(SeoGenerationService $seoGen, bool $overwrite): void
    {
        try {
            $seoGen->generateForSku($this->record->sku, $overwrite);
            Notification::make()
                ->title('SEO сгенерировано')
                ->body('Статус: Черновик. Проверьте и опубликуйте.')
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
    }

    protected function afterSave(): void
    {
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
        return $this->getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
