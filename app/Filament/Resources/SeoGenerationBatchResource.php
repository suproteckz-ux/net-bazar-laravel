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
                        'completed' => 'Завершено',
                        'failed'    => 'Ошибка',
                        'cancelled' => 'Отменено',
                        default     => $state,
                    })
                    ->colors([
                        'info'    => 'pending',
                        'warning' => 'running',
                        'success' => 'completed',
                        'danger'  => ['failed', 'cancelled'],
                    ]),

                Tables\Columns\TextColumn::make('type')
                    ->label('Тип')
                    ->formatStateUsing(fn ($state) => match($state) {
                        'product'  => 'Товары',
                        'category' => 'Категории',
                        'page'     => 'Страницы',
                        default    => $state,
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
                        return "{$done}/{$record->total_items} ({$pct}%)";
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
                    ->formatStateUsing(fn ($state) => '$' . number_format((float) $state, 4))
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
                Tables\Actions\Action::make('cancel')
                    ->label('Отменить')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn ($record) => in_array($record->status, ['pending', 'running']))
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
