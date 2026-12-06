<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CategoryResource\Pages;
use App\Models\KaspiCategory;
use App\Services\Seo\SeoGenerationService;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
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
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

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

                Tables\Columns\TextColumn::make('product_count')
                    ->label('Товаров')
                    ->getStateUsing(function (KaspiCategory $record): int {
                        $likePrefix = str_replace(['%', '_'], ['\%', '\_'], $record->path) . ' > %';
                        $catIds = DB::table('kaspi_categories')
                            ->where('id', $record->id)
                            ->orWhere('path', 'like', $likePrefix)
                            ->pluck('id');
                        return (int) DB::table('product_kaspi_categories as pkc')
                            ->join('products as p', 'p.sku', '=', 'pkc.sku')
                            ->where('p.present', 1)
                            ->whereIn('pkc.category_id', $catIds)
                            ->distinct()
                            ->count('pkc.sku');
                    })
                    ->sortable(false)
                    ->alignCenter(),

                // SEO fill indicators — coloured HTML badges
                Tables\Columns\TextColumn::make('seo_fill')
                    ->label('SEO')
                    ->getStateUsing(function (KaspiCategory $record): string {
                        $o   = $record->override;
                        $ok  = 'style="color:#22c55e;font-weight:600"';
                        $no  = 'style="color:#9ca3af"';
                        $t   = !empty($o?->seo_title)       ? "<span {$ok}>T</span>"   : "<span {$no}>T</span>";
                        $d   = !empty($o?->meta_description) ? "<span {$ok}>D</span>"   : "<span {$no}>D</span>";
                        $h   = !empty($o?->h1)               ? "<span {$ok}>H1</span>"  : "<span {$no}>H1</span>";
                        $txt = !empty($o?->seo_text)         ? "<span {$ok}>Txt</span>" : "<span {$no}>Txt</span>";
                        return "{$t} {$d} {$h} {$txt}";
                    })
                    ->html()
                    ->tooltip('Title · Описание · H1 · SEO-текст'),

                Tables\Columns\IconColumn::make('has_draft')
                    ->label('Черновик')
                    ->getStateUsing(fn (KaspiCategory $record): bool => !empty($record->override?->draft_seo_title))
                    ->boolean()
                    ->trueIcon('heroicon-o-clock')
                    ->falseIcon('heroicon-o-minus-circle')
                    ->trueColor('warning')
                    ->falseColor('gray')
                    ->tooltip('Есть неопубликованный AI-черновик'),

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
            ->bulkActions([
                BulkAction::make('publish_drafts')
                    ->label('Опубликовать черновики')
                    ->icon('heroicon-o-cloud-arrow-up')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Опубликовать черновики выбранных категорий?')
                    ->modalDescription('Черновики без блокирующих предупреждений будут опубликованы. Категории с блокирующими предупреждениями будут пропущены.')
                    ->modalSubmitActionLabel('Опубликовать')
                    ->action(function ($records): void {
                        $service = app(SeoGenerationService::class);
                        $published = 0;
                        $skipped   = 0;
                        $failed    = 0;

                        foreach ($records as $category) {
                            $override = $category->override;
                            if (!$override || empty($override->draft_seo_title)) {
                                $skipped++;
                                continue;
                            }
                            if ($override->has_blocking_warnings) {
                                $skipped++;
                                continue;
                            }
                            try {
                                $service->publishCategoryDraft($category->id);
                                $published++;
                            } catch (\Throwable) {
                                $failed++;
                            }
                        }

                        Notification::make()
                            ->title("Опубликовано: {$published}" . ($skipped ? ", пропущено: {$skipped}" : '') . ($failed ? ", ошибок: {$failed}" : ''))
                            ->color($failed > 0 ? 'warning' : 'success')
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(2)->schema([
                Section::make('Базовая категория (из Kaspi, только для чтения)')
                    ->schema([
                        TextInput::make('id')
                            ->label('ID категории')
                            ->disabled(),
                        TextInput::make('name')
                            ->label('Название из Kaspi')
                            ->disabled()
                            ->helperText('Перезаписывается при каждом импорте из фида'),
                        TextInput::make('path')
                            ->label('Путь в дереве категорий')
                            ->disabled(),
                    ])
                    ->columns(1),

                Section::make('Отображение в каталоге')
                    ->description('Не перезаписываются Kaspi-синком.')
                    ->schema([
                        TextInput::make('display_name')
                            ->label('Название для отображения')
                            ->helperText('Если заполнено — показывается вместо названия из Kaspi')
                            ->maxLength(255),
                        TextInput::make('display_order')
                            ->label('Порядок сортировки')
                            ->numeric()
                            ->helperText('Меньшее число — выше. Пусто — сортировка по алфавиту'),
                    ])
                    ->columns(1),
            ]),

            Grid::make(2)->schema([
                Section::make('SEO (опубликованное)')
                    ->description('Не перезаписываются Kaspi-синком.')
                    ->schema([
                        TextInput::make('seo_title')
                            ->label('Title страницы')
                            ->maxLength(255)
                            ->placeholder('Если пусто — генерируется автоматически'),
                        Textarea::make('meta_description')
                            ->label('Meta description')
                            ->rows(3)
                            ->maxLength(500),
                        TextInput::make('h1')
                            ->label('H1 заголовок')
                            ->maxLength(255)
                            ->placeholder('Если пусто — используется название категории'),
                        Textarea::make('seo_text')
                            ->label('SEO-текст (отображается под товарами)')
                            ->rows(8)
                            ->maxLength(10000),
                    ])
                    ->columns(1),

                Section::make('Состояние черновика')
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
                        Textarea::make('draft_meta_description')
                            ->label('Черновик: Meta description')
                            ->disabled()
                            ->dehydrated(false)
                            ->rows(3)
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
                            ->rows(8)
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ])
                    ->columns(1)
                    ->collapsed()
                    ->collapsible(),
            ]),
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
