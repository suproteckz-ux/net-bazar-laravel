<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SeoProductResource\Pages;
use App\Models\Product;
use App\Models\ProductSeoOverride;
use App\Models\SeoRevision;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Actions\Action as TableAction;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SeoProductResource extends Resource
{
    protected static ?string $model       = Product::class;
    protected static ?string $label       = 'SEO товара';
    protected static ?string $pluralLabel = 'SEO товаров';
    protected static ?string $slug        = 'seo-products';
    protected static ?int    $navigationSort = 2;

    public static function getNavigationIcon(): string|\BackedEnum|\Illuminate\Contracts\Support\Htmlable|null
    {
        return 'heroicon-o-magnifying-glass';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['seoOverride'])
            ->withCount([])
            ->select([
                'products.sku',
                'products.name',
                'products.brand',
                'products.url_slug',
                'products.present',
                'products.available',
                'products.editorial_description',
                'products.source_category_id',
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('sku')
                    ->label('Артикул')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                Tables\Columns\TextColumn::make('name')
                    ->label('Название')
                    ->searchable()
                    ->limit(45)
                    ->tooltip(fn ($record) => $record->name),

                Tables\Columns\TextColumn::make('brand')
                    ->label('Бренд')
                    ->searchable()
                    ->limit(20)
                    ->formatStateUsing(fn ($state) => $state === 'No brand' ? '—' : ($state ?? '—')),

                Tables\Columns\IconColumn::make('present')
                    ->label('Акт.')
                    ->boolean()
                    ->trueColor('success')
                    ->falseColor('danger'),

                Tables\Columns\TextColumn::make('seoOverride.seo_title')
                    ->label('Meta Title')
                    ->limit(40)
                    ->placeholder('авто')
                    ->tooltip(fn ($record) => $record->seoOverride?->seo_title),

                Tables\Columns\TextColumn::make('seoOverride.meta_description')
                    ->label('Meta Description')
                    ->limit(50)
                    ->placeholder('авто')
                    ->tooltip(fn ($record) => $record->seoOverride?->meta_description),

                Tables\Columns\TextColumn::make('seoOverride.h1')
                    ->label('H1')
                    ->limit(35)
                    ->placeholder('авто'),

                Tables\Columns\IconColumn::make('has_editorial_desc')
                    ->label('Описание')
                    ->getStateUsing(fn ($record) => !empty($record->editorial_description))
                    ->boolean()
                    ->trueColor('success')
                    ->falseIcon('heroicon-o-minus')
                    ->trueIcon('heroicon-o-check'),

                Tables\Columns\BadgeColumn::make('seo_status')
                    ->label('SEO статус')
                    ->getStateUsing(function ($record) {
                        $o = $record->seoOverride;
                        if (!$o) {
                            return 'fallback';
                        }
                        $hasTitle = !empty($o->seo_title);
                        $hasDesc  = !empty($o->meta_description);
                        $hasH1    = !empty($o->h1);
                        if ($hasTitle && $hasDesc && $hasH1) {
                            return 'complete';
                        }
                        if ($hasTitle || $hasDesc || $hasH1) {
                            return 'partial';
                        }
                        return 'fallback';
                    })
                    ->colors([
                        'success' => 'complete',
                        'warning' => 'partial',
                        'gray'    => 'fallback',
                    ])
                    ->formatStateUsing(fn ($state) => match($state) {
                        'complete' => 'Готово',
                        'partial'  => 'Частично',
                        default    => 'Авто',
                    }),

                Tables\Columns\TextColumn::make('seoOverride.status')
                    ->label('Статус')
                    ->placeholder('—')
                    ->badge()
                    ->color(fn ($state, $record) => match(true) {
                        $state === 'published' && $record->seoOverride?->isPartial() => 'success',
                        $state === 'pending_approval'                                 => 'warning',
                        default                                                       => 'gray',
                    })
                    ->formatStateUsing(fn ($state, $record) => match(true) {
                        $state === 'published' && $record->seoOverride?->isPartial() => 'Опубл.',
                        $state === 'published'                                        => 'Пусто',
                        $state === 'draft'            => 'Черновик',
                        $state === 'pending_approval' => 'На согл.',
                        default                       => '—',
                    }),

                Tables\Columns\TextColumn::make('seoOverride.updated_at')
                    ->label('Изменено')
                    ->dateTime('d.m.y H:i')
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('present')
                    ->label('Активность')
                    ->options([
                        '1' => 'Активен',
                        '0' => 'Скрыт',
                    ])
                    ->default('1'),

                SelectFilter::make('seo_filled')
                    ->label('SEO заполнено')
                    ->options([
                        'any'      => 'Все',
                        'complete' => 'Полностью',
                        'partial'  => 'Частично',
                        'missing'  => 'Нет SEO',
                    ])
                    ->query(function (Builder $query, array $data) {
                        return match($data['value'] ?? null) {
                            'complete' => $query->whereHas('seoOverride', fn ($q) =>
                                $q->whereNotNull('seo_title')->where('seo_title', '!=', '')
                                  ->whereNotNull('meta_description')->where('meta_description', '!=', '')
                                  ->whereNotNull('h1')->where('h1', '!=', '')
                            ),
                            'partial' => $query->whereHas('seoOverride', fn ($q) =>
                                $q->where(fn ($inner) =>
                                    $inner->whereNotNull('seo_title')->where('seo_title', '!=', '')
                                          ->orWhereNotNull('meta_description')->where('meta_description', '!=', '')
                                          ->orWhereNotNull('h1')->where('h1', '!=', '')
                                )
                            ),
                            'missing' => $query->whereDoesntHave('seoOverride'),
                            default   => $query,
                        };
                    }),

                SelectFilter::make('source')
                    ->label('Источник')
                    ->options([
                        'feed'   => 'Из фида',
                        'manual' => 'Ручные',
                    ]),
            ])
            ->actions([
                EditAction::make()->label('SEO'),
                TableAction::make('view_public')
                    ->label('Страница')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn ($record) => $record->url_slug
                        ? rtrim(config('netbazar.contact.site_url'), '/') . '/product/' . $record->url_slug
                        : null
                    )
                    ->openUrlInNewTab()
                    ->visible(fn ($record) => !empty($record->url_slug)),
            ])
            ->bulkActions([
                BulkAction::make('reset_seo')
                    ->label('Сбросить SEO (вернуть авто)')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->action(function ($records) {
                        foreach ($records as $record) {
                            ProductSeoOverride::where('sku', $record->sku)->delete();
                        }
                    }),
            ]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Данные товара')
                    ->schema([
                        TextInput::make('name')
                            ->label('Название товара')
                            ->disabled()
                            ->dehydrated(false),

                        TextInput::make('brand')
                            ->label('Бренд')
                            ->disabled()
                            ->dehydrated(false)
                            ->formatStateUsing(fn ($state) => $state === 'No brand' ? '—' : ($state ?? '—')),

                        TextInput::make('sku')
                            ->label('Артикул')
                            ->disabled()
                            ->dehydrated(false),

                        TextInput::make('url_slug')
                            ->label('URL Slug')
                            ->disabled()
                            ->dehydrated(false),
                    ])
                    ->columns(2)
                    ->collapsed(),

                Section::make('SEO')
                    ->description('Не перезаписывается при импорте. Пустые поля — используется автоматическое значение.')
                    ->relationship('seoOverride')
                    ->schema([
                        TextInput::make('seo_title')
                            ->label('Meta Title')
                            ->maxLength(255)
                            ->placeholder(fn ($get) => 'Авто: ' . ($get('../../name') ?? 'название') . ' — NetBazar')
                            ->helperText('Рекомендуется 50–70 символов.')
                            ->columnSpan(2),

                        Textarea::make('meta_description')
                            ->label('Meta Description')
                            ->maxLength(500)
                            ->rows(3)
                            ->helperText('Рекомендуется 120–160 символов.')
                            ->columnSpan(2),

                        TextInput::make('h1')
                            ->label('SEO H1')
                            ->maxLength(255)
                            ->helperText('Пусто — используется исходное название товара.')
                            ->columnSpan(2),

                        Select::make('status')
                            ->label('Статус')
                            ->options([
                                'draft'            => 'Черновик',
                                'published'        => 'Опубликовано',
                                'pending_approval' => 'Ожидает согласования',
                            ])
                            ->default('draft')
                            ->columnSpan(1),
                    ])
                    ->columns(2),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSeoProducts::route('/'),
            'edit'  => Pages\EditSeoProduct::route('/{record}/edit'),
        ];
    }
}
