<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ManualCategoryResource\Pages;
use App\Jobs\GenerateManualCategorySeoJob;
use App\Models\ManualCategory;
use App\Models\Product;
use App\Services\Seo\SeoGenerationService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class ManualCategoryResource extends Resource
{
    protected static ?string $model         = ManualCategory::class;
    protected static ?string $label         = 'Ручная категория';
    protected static ?string $pluralLabel   = 'Ручные категории';
    protected static ?int    $navigationSort = 3;

    public static function getNavigationIcon(): string|\BackedEnum|\Illuminate\Contracts\Support\Htmlable|null
    {
        return 'heroicon-o-folder-plus';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'Каталог';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([

            Section::make('Основное')
                ->schema([
                    TextInput::make('name')
                        ->label('Название категории')
                        ->required()
                        ->maxLength(255)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function ($state, callable $set, $get) {
                            if (empty($get('slug'))) {
                                $set('slug', Str::slug($state));
                            }
                        }),

                    TextInput::make('slug')
                        ->label('Slug (URL)')
                        ->required()
                        ->maxLength(255)
                        ->unique(table: 'manual_categories', column: 'slug', ignoreRecord: true)
                        ->rules(['regex:/^[a-z0-9-]+$/'])
                        ->helperText('Только строчные буквы, цифры и дефисы. URL страницы: /category/{slug}'),

                    Toggle::make('is_active')
                        ->label('Активна (показывается на сайте)')
                        ->default(true),

                    TextInput::make('sort_order')
                        ->label('Порядок сортировки')
                        ->numeric()
                        ->default(0)
                        ->helperText('Меньшее число — выше в списке'),
                ])
                ->columns(2),

            Section::make('Расположение в каталоге')
                ->description('Выберите не более одного родителя — Kaspi-категория ИЛИ ручная. Взаимно исключают друг друга.')
                ->schema([
                    Select::make('kaspi_parent_id')
                        ->label('Родительская Kaspi-категория')
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => DB::table('kaspi_categories')
                            ->where('path', 'like', '%' . $search . '%')
                            ->orderBy('path')
                            ->limit(50)
                            ->pluck('path', 'id')
                            ->toArray()
                        )
                        ->getOptionLabelUsing(fn ($value): ?string => DB::table('kaspi_categories')
                            ->where('id', $value)
                            ->value('path')
                        )
                        ->nullable()
                        ->placeholder('— нет —')
                        ->live()
                        ->afterStateUpdated(fn ($state, callable $set) => $state ? $set('parent_id', null) : null)
                        ->rules([
                            fn (Get $get) => function (string $attr, $value, \Closure $fail) use ($get) {
                                if ($value && $get('parent_id')) {
                                    $fail('Нельзя одновременно задать Kaspi-родителя и ручного родителя.');
                                }
                            },
                        ]),

                    Select::make('parent_id')
                        ->label('Родительская ручная категория')
                        ->options(fn () => ManualCategory::where('is_active', true)
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->toArray()
                        )
                        ->searchable()
                        ->nullable()
                        ->placeholder('— нет —')
                        ->live()
                        ->afterStateUpdated(fn ($state, callable $set) => $state ? $set('kaspi_parent_id', null) : null)
                        ->rules([
                            fn (Get $get) => function (string $attr, $value, \Closure $fail) use ($get) {
                                if ($value && $get('kaspi_parent_id')) {
                                    $fail('Нельзя одновременно задать ручного родителя и Kaspi-родителя.');
                                }
                            },
                        ]),
                ])
                ->columns(2),

            Section::make('SEO и контент')
                ->schema([
                    TextInput::make('h1')
                        ->label('H1 заголовок')
                        ->maxLength(255)
                        ->placeholder('Если пусто — используется название'),

                    TextInput::make('seo_title')
                        ->label('Title страницы')
                        ->maxLength(255)
                        ->placeholder('Если пусто — "{name} — NetBazar"'),

                    TextInput::make('seo_description')
                        ->label('Meta description')
                        ->maxLength(500),

                    Textarea::make('description')
                        ->label('Описание (SEO-текст под товарами)')
                        ->rows(5)
                        ->maxLength(10000),
                ])
                ->columns(1),

            Section::make('AI SEO черновик')
                ->description('Автоматически сгенерированный черновик. Проверьте и опубликуйте или отклоните.')
                ->schema([
                    Placeholder::make('draft_preview')
                        ->hiddenLabel()
                        ->content(fn (?ManualCategory $record) => $record?->hasDraft()
                            ? self::renderDraftPreview($record)
                            : new HtmlString('<span style="color:#6b7280;font-size:13px;">Черновик не сгенерирован. Используйте действие «Сгенерировать SEO (AI)» в таблице категорий.</span>')
                        )
                        ->columnSpanFull(),
                ])
                ->columns(1)
                ->collapsible()
                ->collapsed(fn (?ManualCategory $record) => !$record?->hasDraft()),

            Section::make('SERP-превью')
                ->description('Предварительный вид сниппета в результатах поиска Google.')
                ->schema([
                    Placeholder::make('serp_preview')
                        ->hiddenLabel()
                        ->content(fn (?ManualCategory $record) => $record
                            ? self::renderSerpPreview($record)
                            : new HtmlString('<span style="color:#6b7280;font-size:13px;">Сохраните категорию для просмотра сниппета.</span>')
                        )
                        ->columnSpanFull(),
                ])
                ->columns(1)
                ->collapsible()
                ->collapsed(),

            Section::make('Изображение')
                ->schema([
                    FileUpload::make('image_path')
                        ->label('Изображение категории')
                        ->image()
                        ->directory('manual-categories')
                        ->disk('public')
                        ->visibility('public')
                        ->imagePreviewHeight('150')
                        ->nullable(),
                ])
                ->columns(1),

            Section::make('Товары в категории')
                ->description('Поиск по названию или артикулу. Изменения сохраняются вместе с формой.')
                ->schema([
                    Select::make('products')
                        ->label('Назначенные товары')
                        ->relationship(
                            name: 'products',
                            titleAttribute: 'name',
                            modifyQueryUsing: fn ($query) => $query->where('present', 1)->orderBy('name'),
                        )
                        ->multiple()
                        ->searchable()
                        ->preload(false)
                        ->optionsLimit(50)
                        ->getOptionLabelFromRecordUsing(
                            fn (Product $record) => "[{$record->sku}] {$record->name}"
                        ),

                    Textarea::make('bulk_skus')
                        ->label('Массовое добавление товаров (по одному артикулу на строку)')
                        ->helperText('Вставьте артикулы (SKU), каждый на новой строке. Будут добавлены к уже назначенным. Недействительные артикулы игнорируются.')
                        ->rows(5)
                        ->dehydrated(false)
                        ->nullable(),
                ])
                ->columns(1),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Название')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('slug')
                    ->label('Slug')
                    ->searchable()
                    ->copyable()
                    ->formatStateUsing(fn ($state) => '/category/' . $state),
                Tables\Columns\IconColumn::make('is_active')
                    ->label('Активна')
                    ->boolean()
                    ->sortable(),
                Tables\Columns\TextColumn::make('seo_status')
                    ->label('SEO статус')
                    ->badge()
                    ->formatStateUsing(fn ($state) => match ($state) {
                        'published' => 'Опубликовано',
                        'draft'     => 'Черновик',
                        default     => 'Нет SEO',
                    })
                    ->color(fn ($state) => match ($state) {
                        'published' => 'success',
                        'draft'     => 'warning',
                        default     => 'gray',
                    })
                    ->sortable(),
                Tables\Columns\TextColumn::make('products_count')
                    ->label('Товаров')
                    ->getStateUsing(fn (ManualCategory $record) => $record->products()->count())
                    ->sortable(false),
                Tables\Columns\TextColumn::make('updated_at')
                    ->label('Изменена')
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
            ])
            ->defaultSort('sort_order')
            ->filters([
                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Статус')
                    ->trueLabel('Активные')
                    ->falseLabel('Неактивные'),

                Tables\Filters\SelectFilter::make('seo_status')
                    ->label('SEO статус')
                    ->options([
                        'none'      => 'Нет SEO',
                        'draft'     => 'Черновик',
                        'published' => 'Опубликовано',
                    ])
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        'none'      => $query->whereNull('seo_status')->orWhere('seo_status', 'none'),
                        'draft'     => $query->where('seo_status', 'draft'),
                        'published' => $query->where('seo_status', 'published'),
                        default     => $query,
                    }),
            ])
            ->actions([
                EditAction::make(),

                Action::make('generate_seo')
                    ->label('Сгенерировать SEO (AI)')
                    ->icon('heroicon-o-sparkles')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalHeading('Сгенерировать SEO для категории')
                    ->modalDescription('AI сгенерирует черновик SEO-данных. Результат сохранится как черновик для проверки.')
                    ->action(function (ManualCategory $record): void {
                        try {
                            GenerateManualCategorySeoJob::enqueue($record->id, false);
                            Notification::make()
                                ->title('SEO-генерация поставлена в очередь')
                                ->body('Черновик появится через несколько секунд. Обновите страницу.')
                                ->success()
                                ->send();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Ошибка')->body($e->getMessage())->danger()->send();
                        }
                    }),

                Action::make('publish_draft')
                    ->label('Опубликовать черновик')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Опубликовать AI-черновик SEO')
                    ->modalDescription('Черновик будет скопирован в рабочие SEO-поля категории. Действие необратимо.')
                    ->visible(fn (ManualCategory $record) => $record->hasDraft())
                    ->action(function (ManualCategory $record): void {
                        try {
                            app(SeoGenerationService::class)->publishManualCategoryDraft($record->id);
                            Notification::make()
                                ->title('SEO опубликовано')
                                ->body("Черновик категории «{$record->name}» опубликован.")
                                ->success()
                                ->send();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Ошибка')->body($e->getMessage())->danger()->send();
                        }
                    }),

                Action::make('view_storefront')
                    ->label('Открыть на сайте')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->color('gray')
                    ->url(fn (ManualCategory $record) => url('/category/' . $record->slug))
                    ->openUrlInNewTab()
                    ->visible(fn (ManualCategory $record) => $record->is_active),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('generate_seo_bulk')
                        ->label('Сгенерировать SEO (AI)')
                        ->icon('heroicon-o-sparkles')
                        ->color('primary')
                        ->requiresConfirmation()
                        ->modalHeading('Массовая генерация SEO')
                        ->modalDescription('AI-генерация будет поставлена в очередь для выбранных категорий.')
                        ->action(function (Collection $records): void {
                            $count = 0;
                            foreach ($records as $record) {
                                if (GenerateManualCategorySeoJob::enqueue($record->id, false)) {
                                    $count++;
                                }
                            }
                            Notification::make()
                                ->title("Поставлено в очередь: {$count} категорий")
                                ->success()
                                ->send();
                        }),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function renderDraftPreview(ManualCategory $record): HtmlString
    {
        $styles = '<style>
.mc-draft-field{margin-bottom:10px;}
.mc-draft-label{font-size:11px;text-transform:uppercase;margin-bottom:2px;}
.mc-draft-label{color:#6b7280;}
html.dark .mc-draft-label{color:#9ca3af;}
.mc-draft-value{font-size:13px;padding:6px 10px;border-radius:6px;border-left:3px solid #f59e0b;}
.mc-draft-value{background:#fffbeb;color:#111827;}
html.dark .mc-draft-value{background:#1c1810;color:#fef3c7;}
.mc-warn-badge{display:inline-block;background:#fef2f2;border:1px solid #fca5a5;color:#b91c1c;border-radius:4px;padding:2px 6px;font-size:11px;margin:2px 2px 0 0;}
html.dark .mc-warn-badge{background:#2d1515;border-color:#ef4444;color:#fca5a5;}
</style>';

        $title = e($record->draft_seo_title ?? '—');
        $desc  = e($record->draft_meta_description ?? '—');
        $h1    = e($record->draft_h1 ?? '—');
        $text  = e(mb_substr($record->draft_seo_text ?? '—', 0, 300));
        $aiGen = $record->seo_ai_generated ? ' <small style="color:#6b7280;">(AI)</small>' : '';

        $warnings = '';
        if (!empty($record->ai_warnings)) {
            foreach ((array) $record->ai_warnings as $w) {
                $warnings .= '<span class="mc-warn-badge">⚠ ' . e(is_string($w) ? $w : ($w['message'] ?? '')) . '</span>';
            }
            $warnings = '<div style="margin-top:8px;">' . $warnings . '</div>';
        }

        return new HtmlString(
            $styles
            . '<div>'
            . '<div class="mc-draft-field"><div class="mc-draft-label">Черновик Title' . $aiGen . '</div><div class="mc-draft-value">' . $title . '</div></div>'
            . '<div class="mc-draft-field"><div class="mc-draft-label">Черновик Meta description</div><div class="mc-draft-value">' . $desc . '</div></div>'
            . '<div class="mc-draft-field"><div class="mc-draft-label">Черновик H1</div><div class="mc-draft-value">' . $h1 . '</div></div>'
            . '<div class="mc-draft-field"><div class="mc-draft-label">Черновик SEO-текст (фрагмент)</div><div class="mc-draft-value" style="white-space:pre-wrap;">' . $text . '</div></div>'
            . $warnings
            . '</div>'
        );
    }

    public static function renderSerpPreview(ManualCategory $record): HtmlString
    {
        $title  = $record->seo_title    ?: ($record->name . ' — NetBazar');
        $desc   = $record->seo_description ?: 'Купите товары из категории ' . $record->name . ' по лучшим ценам на NetBazar.kz';
        $url    = 'net-bazar.kz/category/' . $record->slug;

        // If draft exists, show draft values in comparison
        $draftHint = '';
        if ($record->hasDraft()) {
            $dt = $record->draft_seo_title ?? $title;
            $dd = $record->draft_meta_description ?? $desc;
            $draftHint = '<div style="margin-top:12px;font-size:11px;color:#f59e0b;">Черновик ожидает публикации — сниппет отображает текущие опубликованные значения.</div>';
            unset($dt, $dd);
        }

        $styles = '<style>
.mc-serp-box{border-radius:8px;padding:14px 18px;max-width:600px;}
.mc-serp-box{background:#fff;border:1px solid #e5e7eb;}
html.dark .mc-serp-box{background:#1e2433;border-color:#374151;}
.mc-serp-url{font-size:12px;margin-bottom:2px;}
.mc-serp-url{color:#0f9d58;}
html.dark .mc-serp-url{color:#34d399;}
.mc-serp-title{font-size:18px;font-weight:400;margin-bottom:4px;line-height:1.3;}
.mc-serp-title{color:#1a0dab;}
html.dark .mc-serp-title{color:#8ab4f8;}
.mc-serp-desc{font-size:13px;line-height:1.5;}
.mc-serp-desc{color:#545454;}
html.dark .mc-serp-desc{color:#bdc1c6;}
.mc-serp-ruler{font-size:11px;text-align:right;margin-top:4px;}
.mc-serp-ruler{color:#9ca3af;}
</style>';

        $titleLen = mb_strlen($title);
        $descLen  = mb_strlen($desc);
        $titleColor = $titleLen > 60 ? 'color:#ef4444;' : '';
        $descColor  = $descLen  > 160 ? 'color:#ef4444;' : '';

        return new HtmlString(
            $styles
            . '<div class="mc-serp-box">'
            . '<div class="mc-serp-url">' . e($url) . '</div>'
            . '<div class="mc-serp-title">' . e(mb_substr($title, 0, 70)) . '</div>'
            . '<div class="mc-serp-desc">' . e(mb_substr($desc, 0, 165)) . '</div>'
            . '</div>'
            . '<div class="mc-serp-ruler"><span style="' . $titleColor . '">Title: ' . $titleLen . '/60</span>'
            .   ' &nbsp; <span style="' . $descColor . '">Desc: ' . $descLen . '/160</span></div>'
            . $draftHint
        );
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListManualCategories::route('/'),
            'create' => Pages\CreateManualCategory::route('/create'),
            'edit'   => Pages\EditManualCategory::route('/{record}/edit'),
        ];
    }
}
