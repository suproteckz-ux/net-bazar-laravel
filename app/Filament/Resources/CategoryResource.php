<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CategoryResource\Pages;
use App\Jobs\GenerateCategorySeoJob;
use App\Models\KaspiCategory;
use App\Models\SeoGenerationBatch;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class CategoryResource extends Resource
{
    protected static ?string $model         = KaspiCategory::class;
    protected static ?string $label         = 'Категория';
    protected static ?string $pluralLabel   = 'Категории';
    protected static ?int    $navigationSort = 2;

    public static function getNavigationIcon(): string|\BackedEnum|\Illuminate\Contracts\Support\Htmlable|null
    {
        return 'heroicon-o-folder';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'Каталог';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('ID')
                    ->limit(30)
                    ->searchable(),
                Tables\Columns\TextColumn::make('name')
                    ->label('Название (Kaspi)')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('override.display_name')
                    ->label('Отображаемое название')
                    ->placeholder('—')
                    ->limit(50),
                Tables\Columns\TextColumn::make('path')
                    ->label('Путь')
                    ->limit(60)
                    ->toggleable(isToggledHiddenByDefault: true),

                // SEO fill indicators: T D H1 Txt
                Tables\Columns\TextColumn::make('seo_fill')
                    ->label('SEO')
                    ->getStateUsing(function (KaspiCategory $record): string {
                        $o = $record->override;
                        $t   = !empty($o?->seo_title)       ? '✓T ' : '—T ';
                        $d   = !empty($o?->meta_description) ? '✓D ' : '—D ';
                        $h   = !empty($o?->h1)               ? '✓H1 ' : '—H1 ';
                        $txt = !empty($o?->seo_text)         ? '✓Txt' : '—Txt';
                        return $t . $d . $h . $txt;
                    })
                    ->html()
                    ->tooltip('Title / Description / H1 / SEO-текст'),

                // Pending draft indicator
                Tables\Columns\IconColumn::make('has_draft')
                    ->label('Черновик')
                    ->getStateUsing(fn (KaspiCategory $record): bool => !empty($record->override?->draft_seo_title))
                    ->boolean()
                    ->trueIcon('heroicon-o-clock')
                    ->falseIcon('heroicon-o-minus-circle')
                    ->trueColor('warning')
                    ->falseColor('gray')
                    ->tooltip('Есть неопубликованный AI-черновик'),

                // Warning indicator
                Tables\Columns\TextColumn::make('warning_level')
                    ->label('⚠')
                    ->getStateUsing(function (KaspiCategory $record): ?string {
                        $o = $record->override;
                        if (!$o) return null;
                        if ($o->has_blocking_warnings) return '⛔';
                        $warnings = is_array($o->ai_warnings) ? array_filter($o->ai_warnings) : [];
                        return !empty($warnings) ? '⚠' : null;
                    })
                    ->placeholder('—')
                    ->color(fn (?string $state) => match($state) {
                        '⛔' => 'danger',
                        '⚠' => 'warning',
                        default => null,
                    })
                    ->tooltip(fn (?string $state) => match($state) {
                        '⛔' => 'Блокирующие предупреждения AI',
                        '⚠' => 'Информационные предупреждения AI',
                        default => 'Нет предупреждений',
                    }),

                Tables\Columns\TextColumn::make('override.seo_status')
                    ->label('Статус SEO')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => match($state) {
                        'draft'     => 'Черновик',
                        'published' => 'Опубликовано',
                        default     => '—',
                    })
                    ->color(fn (?string $state) => match($state) {
                        'draft'     => 'warning',
                        'published' => 'success',
                        default     => 'gray',
                    }),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('seo_status')
                    ->label('Статус SEO')
                    ->options([
                        'none'      => 'Нет SEO',
                        'draft'     => 'Черновик',
                        'published' => 'Опубликовано',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;
                        if (!$value) return $query;
                        if ($value === 'none') {
                            return $query->whereDoesntHave('override', fn ($q) => $q->whereNotNull('seo_title')->where('seo_title', '!=', ''));
                        }
                        return $query->whereHas('override', fn ($q) => $q->where('seo_status', $value));
                    }),

                SelectFilter::make('has_draft')
                    ->label('Черновик')
                    ->options([
                        '1' => 'Есть черновик',
                        '0' => 'Нет черновика',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;
                        if ($value === null || $value === '') return $query;
                        if ($value === '1') {
                            return $query->whereHas('override', fn ($q) => $q->whereNotNull('draft_seo_title')->where('draft_seo_title', '!=', ''));
                        }
                        return $query->where(fn ($q) => $q
                            ->whereDoesntHave('override')
                            ->orWhereHas('override', fn ($q2) => $q2->whereNull('draft_seo_title')->orWhere('draft_seo_title', ''))
                        );
                    }),

                SelectFilter::make('warnings')
                    ->label('Предупреждения AI')
                    ->options([
                        'blocking' => 'Блокирующие',
                        'any'      => 'Любые',
                        'none'     => 'Без предупреждений',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;
                        if (!$value) return $query;
                        return match($value) {
                            'blocking' => $query->whereHas('override', fn ($q) => $q->where('has_blocking_warnings', true)),
                            'any'      => $query->whereHas('override', fn ($q) =>
                                $q->whereNotNull('ai_warnings')
                                  ->whereNotIn('ai_warnings', ['null', '[]', '""', ''])
                            ),
                            'none'     => $query->whereHas('override', fn ($q) =>
                                $q->where(fn ($q2) =>
                                    $q2->whereNull('ai_warnings')
                                       ->orWhereIn('ai_warnings', ['null', '[]', '""', ''])
                                )->where('has_blocking_warnings', false)
                            ),
                            default    => $query,
                        };
                    }),
            ])
            ->actions([
                EditAction::make(),
            ])
            ->bulkActions([]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Базовая категория (из Kaspi, только для чтения)')
                ->schema([
                    TextInput::make('id')
                        ->label('ID категории')
                        ->disabled(),
                    TextInput::make('name')
                        ->label('Название из Kaspi')
                        ->disabled()
                        ->helperText('Перезаписывается при каждом импорте из фида — не редактировать'),
                    TextInput::make('path')
                        ->label('Путь в дереве категорий')
                        ->disabled(),
                ])
                ->columns(1),

            Section::make('Отображение в каталоге')
                ->description('Сохраняются между импортами. Не перезаписываются Kaspi-синком.')
                ->schema([
                    TextInput::make('display_name')
                        ->label('Название для отображения')
                        ->helperText('Если заполнено — показывается вместо названия из Kaspi на сайте')
                        ->maxLength(255),
                    TextInput::make('display_order')
                        ->label('Порядок сортировки')
                        ->numeric()
                        ->helperText('Меньшее число — выше в списке. Оставьте пустым — сортировка по алфавиту'),
                ])
                ->columns(2),

            Section::make('SEO')
                ->description('Не перезаписываются Kaspi-синком.')
                ->schema([
                    TextInput::make('seo_title')
                        ->label('Title страницы')
                        ->maxLength(255)
                        ->placeholder('Если пусто — генерируется автоматически'),
                    TextInput::make('meta_description')
                        ->label('Meta description')
                        ->maxLength(500),
                    TextInput::make('h1')
                        ->label('H1 заголовок')
                        ->maxLength(255)
                        ->placeholder('Если пусто — используется название категории'),
                    Textarea::make('seo_text')
                        ->label('SEO-текст (отображается под товарами)')
                        ->rows(6)
                        ->maxLength(10000),
                ])
                ->columns(1),

            Section::make('AI Черновик SEO')
                ->description('Последний черновик, сгенерированный AI. Нажмите «Опубликовать черновик SEO» в заголовке, чтобы применить на сайт.')
                ->schema([
                    Placeholder::make('draft_notice')
                        ->label('')
                        ->content(fn ($record) => !empty($record?->override?->draft_seo_title)
                            ? new HtmlString('<span class="text-sm text-amber-600 dark:text-amber-400 font-medium">⚠ Есть неопубликованный черновик — проверьте поля ниже и опубликуйте.</span>')
                            : new HtmlString('<span class="text-sm text-gray-400">Черновик отсутствует. Нажмите «Сгенерировать SEO» для создания.</span>')
                        )
                        ->columnSpanFull(),
                    TextInput::make('draft_seo_title')
                        ->label('Черновик: Title')
                        ->disabled()
                        ->dehydrated(false)
                        ->placeholder('—'),
                    TextInput::make('draft_meta_description')
                        ->label('Черновик: Meta description')
                        ->disabled()
                        ->dehydrated(false)
                        ->placeholder('—'),
                    TextInput::make('draft_h1')
                        ->label('Черновик: H1')
                        ->disabled()
                        ->dehydrated(false)
                        ->placeholder('—'),
                    Textarea::make('draft_seo_text')
                        ->label('Черновик: SEO-текст')
                        ->disabled()
                        ->dehydrated(false)
                        ->rows(4)
                        ->placeholder('—')
                        ->columnSpanFull(),
                ])
                ->columns(1)
                ->collapsed()
                ->collapsible(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCategories::route('/'),
            'edit'  => Pages\EditCategory::route('/{record}/edit'),
        ];
    }
}
