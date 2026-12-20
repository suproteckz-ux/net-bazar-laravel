<?php

namespace App\Filament\Resources\SeoGenerationBatchResource\Pages;

use App\Filament\Resources\SeoGenerationBatchResource;
use App\Models\SeoGenerationBatch;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

class ListSeoGenerationBatches extends ListRecords
{
    protected static string $resource = SeoGenerationBatchResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [
            // Repair batches stuck at 'paused' when all items were actually
            // processed — historical artefact of BUG-02 (NB-SEO-08).
            Action::make('repair_stuck')
                ->label('Восстановить статусы')
                ->icon('heroicon-o-wrench-screwdriver')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Восстановить «зависшие» пакеты?')
                ->modalDescription('Пакеты со статусом «Пауза (пилот)», у которых все задания фактически выполнены, будут переведены в «Завершено». Незавершённые паузы не затрагиваются.')
                ->action(function () {
                    $count = SeoGenerationBatch::repairStuck();
                    Notification::make()
                        ->title($count > 0
                            ? "Восстановлено пакетов: {$count}"
                            : 'Зависших пакетов не найдено')
                        ->color($count > 0 ? 'success' : 'info')
                        ->send();
                }),
        ];
    }
}
