<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SeoGenerationBatchResource\Pages;
use App\Models\SeoGenerationBatch;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class SeoGenerationBatchResource extends Resource
{
    protected static ?string $model       = SeoGenerationBatch::class;
    protected static ?string $label       = 'Задание генерации';
    protected static ?string $pluralLabel = 'Задания генерации';
    protected static ?string $slug        = 'seo-batches';
    protected static ?int    $navigationSort = 5;

    public static function getNavigationIcon(): string|\BackedEnum|\Illuminate\Contracts\Support\Htmlable|null
    {
        return 'heroicon-o-queue-list';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\BadgeColumn::make('status')
                    ->label('Статус')
                    ->formatStateUsing(fn ($state) => match($state) {
                        'pending'   => 'Ожидание',
                        'running'   => 'Выполняется',
                        'paused'    => 'Пауза (пилот)',
                        'completed' => 'Завершено',
                        'failed'    => 'Ошибка',
                        'cancelled' => 'Отменено',
                        default     => $state,
                    })
                    ->colors([
                        'info'    => 'pending',
                        'warning' => ['running', 'paused'],
                        'success' => 'completed',
                        'danger'  => ['failed', 'cancelled'],
                    ]),

                Tables\Columns\TextColumn::make('type')
                    ->label('Тип')
                    ->formatStateUsing(fn ($state) => match($state) {
                        'product'                  => 'Товары',
                        'primary_pipeline'         => 'Первичный пайплайн',
                        'category'                 => 'Kaspi-категории',
                        'manual_category_pipeline' => 'Ручные категории',
                        'page'                     => 'Страницы',
                        default                    => $state,
                    }),

                Tables\Columns\TextColumn::make('filter_description')
                    ->label('Охват')
                    ->limit(50)
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('progress')
                    ->label('Прогресс')
                    ->getStateUsing(function ($record) {
                        $done = $record->success_count + $record->error_count + $record->skipped_count;
                        $pct  = $record->total_items > 0
                            ? (int) round($done / $record->total_items * 100)
                            : 0;
                        $pilot = $record->pilot_limit ? " / пилот {$record->pilot_limit}" : '';
                        return "{$done}/{$record->total_items} ({$pct}%){$pilot}";
                    }),

                Tables\Columns\TextColumn::make('success_count')
                    ->label('✓ Ок')
                    ->sortable(),

                Tables\Columns\TextColumn::make('error_count')
                    ->label('✗ Ошибок')
                    ->color(fn ($state) => $state > 0 ? 'danger' : null)
                    ->sortable(),

                Tables\Columns\TextColumn::make('skipped_count')
                    ->label('→ Пропущено')
                    ->sortable(),

                Tables\Columns\TextColumn::make('actual_cost_usd')
                    ->label('Расход $')
                    ->getStateUsing(function ($record) {
                        $cost = (float) $record->actual_cost_usd;
                        // Completed with positive success count but zero cost = historical batch
                        // completed before per-job cost tracking was introduced (e937e02).
                        // ai_usage_logs has no batch_id column, so the cost cannot be recovered.
                        if ($record->status === 'completed' && $cost === 0.0 && $record->success_count > 0) {
                            return 'Недоступно';
                        }
                        return '$' . number_format($cost, 4);
                    })
                    ->sortable(),

                Tables\Columns\TextColumn::make('started_by')
                    ->label('Запустил')
                    ->limit(25)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('started_at')
                    ->label('Запущено')
                    ->dateTime('d.m.y H:i')
                    ->placeholder('—')
                    ->sortable(),

                Tables\Columns\TextColumn::make('completed_at')
                    ->label('Завершено')
                    ->dateTime('d.m.y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->actions([
                // Set a pilot limit — batch pauses after N successes for quality review
                Action::make('set_pilot')
                    ->label(fn ($record) => in_array($record->type, ['category', 'manual_category_pipeline'])
                        ? 'Пилот: 5 категорий'
                        : 'Пилот: 10 товаров'
                    )
                    ->icon('heroicon-o-beaker')
                    ->color('info')
                    ->requiresConfirmation()
                    ->modalHeading(fn ($record) => in_array($record->type, ['category', 'manual_category_pipeline'])
                        ? 'Включить пилотный режим (5 категорий)?'
                        : 'Включить пилотный режим (10 товаров)?'
                    )
                    ->modalDescription(fn ($record) => in_array($record->type, ['category', 'manual_category_pipeline'])
                        ? 'Задание обработает 5 категорий и автоматически встанет на паузу для проверки качества. Затем нажмите «Возобновить» чтобы продолжить с оставшимися.'
                        : 'Задание обработает 10 товаров и автоматически встанет на паузу для проверки качества. Затем нажмите «Возобновить» чтобы продолжить с оставшимися.'
                    )
                    ->visible(fn ($record) => in_array($record->status, ['pending', 'running']) && !$record->pilot_limit)
                    ->action(fn ($record) => $record->update([
                        'pilot_limit' => in_array($record->type, ['category', 'manual_category_pipeline']) ? 5 : 10,
                        'status'      => 'running',
                    ])),

                // Resume a paused batch — clears pilot limit and resumes processing
                Action::make('resume')
                    ->label('Возобновить')
                    ->icon('heroicon-o-play')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Возобновить обработку?')
                    ->modalDescription('Пилотный лимит будет снят. Убедитесь, что в настройках AI включена автопубликация (если нужна). Задание продолжит обработку оставшихся товаров.')
                    ->visible(fn ($record) => $record->status === 'paused')
                    ->action(fn ($record) => $record->update(['status' => 'running', 'pilot_limit' => null])),

                // Cancel a running or pending batch
                Action::make('cancel')
                    ->label('Отменить')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn ($record) => in_array($record->status, ['pending', 'running', 'paused']))
                    ->action(fn ($record) => $record->update([
                        'status'       => 'cancelled',
                        'completed_at' => now(),
                    ])),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSeoGenerationBatches::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
