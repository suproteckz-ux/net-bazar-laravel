<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SeoProductResource\Pages;
use App\Jobs\GenerateProductSeoJob;
use App\Services\SkuNormalizer;
use App\Models\Product;
use App\Models\ProductSeoOverride;
use App\Models\SeoAiSetting;
use App\Services\Seo\SeoGenerationService;
use Filament\Actions\Action as TableAction;
use Filament\Notifications\Notification;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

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

    public static function form(Schema $schema): Schema
    {
        return $schema->components([

            // Block 1: Product context (collapsed)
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

                    Textarea::make('editorial_description')
                        ->label('Редакционное описание (на products)')
                        ->disabled()
                        ->dehydrated(false)
                        ->rows(3)
                        ->columnSpanFull(),
                ])
                ->columns(2)
                ->collapsed(),

            // Block 2+3: SEO editing via relationship
            Section::make('SEO')
                ->description('Пустые поля — используется автоматическое значение на основе названия товара.')
                ->relationship('seoOverride')
                ->schema([

                    // AI info banner (shown when record is AI-generated)
                    Placeholder::make('ai_info_banner')
                        ->label('')
                        ->content(fn ($record) => $record?->ai_generated
                            ? new HtmlString(
                                '<div class="rounded-md bg-primary-50 dark:bg-primary-900/20 border border-primary-200 dark:border-primary-800 px-4 py-2 text-sm text-primary-700 dark:text-primary-300">'
                                . '✦ Сгенерировано AI'
                                . ($record->ai_model ? ' · ' . e($record->ai_model) : '')
                                . ($record->generated_at ? ' · ' . $record->generated_at->format('d.m.Y H:i') : '')
                                . '</div>'
                            )
                            : new HtmlString('')
                        )
                        ->columnSpanFull()
                        ->visible(fn ($record) => (bool) $record?->ai_generated),

                    TextInput::make('seo_title')
                        ->label('Meta Title')
                        ->maxLength(255)
                        ->helperText('Рекомендуется 50–70 символов.')
                        ->live(debounce: 600)
                        ->columnSpanFull(),

                    Textarea::make('meta_description')
                        ->label('Meta Description')
                        ->maxLength(500)
                        ->rows(3)
                        ->helperText('Рекомендуется 120–160 символов.')
                        ->live(debounce: 600)
                        ->columnSpanFull(),

                    TextInput::make('h1')
                        ->label('SEO H1')
                        ->maxLength(255)
                        ->helperText('Пусто — используется исходное название товара.')
                        ->columnSpanFull(),

                    Textarea::make('draft_editorial_description')
                        ->label('Редакционное описание (черновик)')
                        ->rows(5)
                        ->maxLength(2000)
                        ->helperText('Черновик. При публикации SEO скопируется в карточку товара.')
                        ->columnSpanFull(),

                    Select::make('status')
                        ->label('Статус')
                        ->options([
                            'draft'            => 'Черновик',
                            'pending_approval' => 'Ожидает согласования',
                            'approved'         => 'Согласовано',
                            'published'        => 'Опубликовано',
                        ])
                        ->default('draft'),
                ])
                ->columns(1),

            // Block 4: SERP Preview
            Section::make('Превью в поисковике')
                ->description('Отражает последнее сохранённое состояние.')
                ->schema([
                    Placeholder::make('serp_preview')
                        ->label('')
                        ->content(function ($record) {
                            $seo   = $record?->seoOverride;
                            $title = $seo?->seo_title ?: ($record?->name ?? 'Название товара');
                            $desc  = $seo?->meta_description ?: '';
                            $slug  = $record?->url_slug ?? 'product';
                            $url   = 'net-bazar.kz/product/' . e($slug);

                            $titleTrunc = mb_strlen($title) > 70 ? mb_substr($title, 0, 67) . '…' : $title;
                            $descTrunc  = mb_strlen($desc) > 160 ? mb_substr($desc, 0, 157) . '…' : $desc;

                            return new HtmlString(
                                '<div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-5 max-w-2xl font-sans">'
                                . '<div class="text-xs text-green-700 dark:text-green-500 mb-1 truncate">' . $url . '</div>'
                                . '<div class="text-blue-700 dark:text-blue-400 text-lg font-medium hover:underline cursor-default leading-snug">' . e($titleTrunc) . '</div>'
                                . ($descTrunc
                                    ? '<div class="text-gray-600 dark:text-gray-400 text-sm mt-1 leading-relaxed">' . e($descTrunc) . '</div>'
                                    : '<div class="text-gray-400 text-sm mt-1 italic">Meta description не задан</div>')
                                . '</div>'
                            );
                        })
                        ->columnSpanFull(),
                ])
                ->collapsible()
                ->collapsed(false),

            // Block 4b: AI validation results (warnings from last generation)
            Section::make('Результаты проверки AI')
                ->schema([
                    Placeholder::make('ai_validation_results')
                        ->label('')
                        ->content(function ($record) {
                            $override = $record?->seoOverride;
                            if (!$override) {
                                return new HtmlString('<p class="text-sm text-gray-400">SEO не сгенерировано.</p>');
                            }

                            $warnings = is_array($override->ai_warnings) ? array_values(array_filter($override->ai_warnings)) : [];
                            $missing  = is_array($override->ai_missing_info) ? array_values(array_filter($override->ai_missing_info)) : [];
                            $blocking = (bool) $override->has_blocking_warnings;

                            if (!$blocking && empty($warnings) && empty($missing)) {
                                return new HtmlString(
                                    '<span class="text-sm text-green-600">✓ Предупреждений нет</span>'
                                );
                            }

                            $html = '';

                            if ($blocking) {
                                $html .= '<div class="rounded-md bg-red-50 dark:bg-red-900/20 border border-red-300 dark:border-red-700 px-4 py-2 mb-3 text-sm text-red-700 dark:text-red-300">'
                                       . '⛔ <strong>Блокирующие предупреждения:</strong> публикация запрещена до устранения противоречий.'
                                       . '</div>';
                            }

                            if (!empty($warnings)) {
                                $html .= '<p class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Предупреждения:</p>'
                                       . '<ul class="ml-4 text-sm text-gray-600 dark:text-gray-400 list-disc space-y-0.5 mb-3">';
                                foreach ($warnings as $w) {
                                    $html .= '<li>' . e((string) $w) . '</li>';
                                }
                                $html .= '</ul>';
                            }

                            if (!empty($missing)) {
                                $html .= '<p class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Недостающие данные:</p>'
                                       . '<ul class="ml-4 text-sm text-gray-500 dark:text-gray-500 list-disc space-y-0.5">';
                                foreach ($missing as $m) {
                                    $html .= '<li>' . e((string) $m) . '</li>';
                                }
                                $html .= '</ul>';
                            }

                            return new HtmlString($html);
                        })
                        ->columnSpanFull(),
                ])
                ->collapsible()
                ->collapsed(false)
                ->visible(fn ($record) => $record?->seoOverride !== null),

            // Block 5: AI context diagnostics (collapsed — read-only)
            Section::make('Данные для AI')
                ->description('Контекст, который передаётся AI при генерации SEO. Только для чтения.')
                ->schema([
                    Placeholder::make('ai_context_info')
                        ->label('')
                        ->content(function ($record) {
                            $sku = $record?->sku;
                            if (!$sku) {
                                return new HtmlString('<p class="text-sm text-gray-400">Нет данных.</p>');
                            }

                            $kaspiCat = DB::table('product_kaspi_categories as pkc')
                                ->join('kaspi_categories as kc', 'kc.id', '=', 'pkc.category_id')
                                ->where('pkc.sku', $sku)
                                ->orderByRaw('LENGTH(kc.path) DESC')
                                ->select('kc.id', 'kc.name', 'kc.path')
                                ->first();

                            $displayName = null;
                            if ($kaspiCat?->id) {
                                $displayName = DB::table('kaspi_category_overrides')
                                    ->where('category_id', $kaspiCat->id)
                                    ->value('display_name');
                            }

                            $manualCats = DB::table('product_manual_categories as pmc')
                                ->join('manual_categories as mc', 'mc.id', '=', 'pmc.manual_category_id')
                                ->where('pmc.sku', $sku)
                                ->where('mc.is_active', true)
                                ->orderBy('pmc.sort_order')
                                ->pluck('mc.name')
                                ->toArray();

                            $kaspiRow = DB::table('kaspi_content')->where('sku', $sku)->first(['description', 'attributes_json']);
                            $attrCount = 0;
                            if (!empty($kaspiRow?->attributes_json)) {
                                $decoded   = json_decode($kaspiRow->attributes_json, true);
                                $attrCount = is_array($decoded) ? count($decoded) : 0;
                            }
                            $hasDesc = !empty($kaspiRow?->description);
                            $brand   = ($record->brand && $record->brand !== 'No brand') ? $record->brand : null;

                            try {
                                $aiModel = SeoAiSetting::current()->model;
                            } catch (\Throwable) {
                                $aiModel = 'mock';
                            }

                            $rows = [
                                ['Категория Kaspi',    $displayName ?: ($kaspiCat?->name ?? '—')],
                                ['Иерархия',          $kaspiCat?->path ? mb_substr($kaspiCat->path, 0, 70) : '—'],
                                ['Категории сайта',   $manualCats ? implode(', ', $manualCats) : '—'],
                                ['Характеристики',    $attrCount > 0 ? "✓ $attrCount шт." : '—'],
                                ['Описание Kaspi',    $hasDesc ? '✓ Есть' : '—'],
                                ['Бренд',             $brand ?? '— (No brand — штатное значение)'],
                                ['Модель AI',         $aiModel],
                            ];

                            $html = '<dl class="grid grid-cols-2 gap-x-6 gap-y-1 text-sm max-w-xl">';
                            foreach ($rows as [$label, $value]) {
                                $html .= '<dt class="text-gray-500">' . e($label) . '</dt>'
                                       . '<dd class="font-medium">' . e($value) . '</dd>';
                            }
                            return new HtmlString($html . '</dl>');
                        })
                        ->columnSpanFull(),
                ])
                ->collapsed()
                ->collapsible(),

            // Block 6: Revision history (collapsed)
            Section::make('История изменений')
                ->schema([
                    Placeholder::make('revision_history')
                        ->label('')
                        ->content(function ($record) {
                            $revisions = $record?->seoOverride?->revisions()
                                ->orderByDesc('created_at')
                                ->limit(20)
                                ->get(['field', 'old_value', 'new_value', 'source', 'changed_by', 'ai_model', 'created_at']);

                            if (!$revisions || $revisions->isEmpty()) {
                                return new HtmlString('<p class="text-sm text-gray-400">История пуста.</p>');
                            }

                            $fieldLabels = [
                                'seo_title'        => 'Meta Title',
                                'meta_description' => 'Meta Desc.',
                                'h1'               => 'H1',
                                'status'           => 'Статус',
                            ];
                            $sourceLabels = [
                                'ai'     => 'AI',
                                'manual' => 'Вручную',
                            ];

                            $rows = '';
                            foreach ($revisions as $rev) {
                                $field  = $fieldLabels[$rev->field] ?? $rev->field;
                                $source = $sourceLabels[$rev->source] ?? $rev->source;
                                $who    = $rev->ai_model ?: $rev->changed_by ?: '—';
                                $date   = $rev->created_at ? $rev->created_at->format('d.m.y H:i') : '';
                                $old    = mb_strlen((string) $rev->old_value) > 40
                                    ? mb_substr($rev->old_value, 0, 37) . '…' : ($rev->old_value ?: '—');
                                $new    = mb_strlen((string) $rev->new_value) > 40
                                    ? mb_substr($rev->new_value, 0, 37) . '…' : ($rev->new_value ?: '—');

                                $rows .= '<tr class="border-t border-gray-100 dark:border-gray-800">'
                                    . '<td class="py-1 pr-3 text-gray-500">' . e($date) . '</td>'
                                    . '<td class="py-1 pr-3">' . e($field) . '</td>'
                                    . '<td class="py-1 pr-3">' . e($source) . ' · ' . e($who) . '</td>'
                                    . '<td class="py-1 pr-3 text-red-500 line-through">' . e($old) . '</td>'
                                    . '<td class="py-1 text-green-600">' . e($new) . '</td>'
                                    . '</tr>';
                            }

                            return new HtmlString(
                                '<div class="overflow-x-auto">'
                                . '<table class="w-full text-xs">'
                                . '<thead><tr class="text-left text-gray-400">'
                                . '<th class="pb-1 pr-3">Время</th>'
                                . '<th class="pb-1 pr-3">Поле</th>'
                                . '<th class="pb-1 pr-3">Источник</th>'
                                . '<th class="pb-1 pr-3">Было</th>'
                                . '<th class="pb-1">Стало</th>'
                                . '</tr></thead>'
                                . '<tbody>' . $rows . '</tbody>'
                                . '</table>'
                                . '</div>'
                            );
                        })
                        ->columnSpanFull(),
                ])
                ->collapsed()
                ->collapsible(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Primary: product name + sku as subtitle, present indicator colour
                Tables\Columns\TextColumn::make('name')
                    ->label('Товар')
                    ->searchable()
                    ->sortable()
                    ->tooltip(fn ($record) => $record->name)
                    ->limit(48)
                    ->description(function ($record) {
                        $brand = ($record->brand && $record->brand !== 'No brand') ? $record->brand : null;
                        return $record->sku . ($brand ? ' · ' . $brand : '');
                    })
                    ->color(fn ($record) => $record->present ? null : 'gray'),

                // Compact fill indicators — icon per SEO field
                Tables\Columns\IconColumn::make('has_title')
                    ->label('T')
                    ->getStateUsing(fn ($record) => !empty($record->seoOverride?->seo_title))
                    ->boolean()
                    ->trueColor('success')
                    ->falseColor('gray')
                    ->trueIcon('heroicon-m-check')
                    ->falseIcon('heroicon-m-minus'),

                Tables\Columns\IconColumn::make('has_desc')
                    ->label('D')
                    ->getStateUsing(fn ($record) => !empty($record->seoOverride?->meta_description))
                    ->boolean()
                    ->trueColor('success')
                    ->falseColor('gray')
                    ->trueIcon('heroicon-m-check')
                    ->falseIcon('heroicon-m-minus'),

                Tables\Columns\IconColumn::make('has_h1')
                    ->label('H1')
                    ->getStateUsing(fn ($record) => !empty($record->seoOverride?->h1))
                    ->boolean()
                    ->trueColor('success')
                    ->falseColor('gray')
                    ->trueIcon('heroicon-m-check')
                    ->falseIcon('heroicon-m-minus'),

                Tables\Columns\IconColumn::make('has_editorial')
                    ->label('Ред.')
                    ->getStateUsing(fn ($record) => !empty($record->editorial_description))
                    ->boolean()
                    ->trueColor('info')
                    ->falseColor('gray')
                    ->trueIcon('heroicon-m-document-text')
                    ->falseIcon('heroicon-m-minus'),

                // Hidden SKU column — makes sku searchable (cyrillic/latin normalised)
                Tables\Columns\TextColumn::make('sku')
                    ->label('Артикул')
                    ->searchable(query: function ($query, string $search): void {
                        foreach (SkuNormalizer::variants($search) as $i => $v) {
                            $i === 0
                                ? $query->where('products.sku', 'like', '%' . $v . '%')
                                : $query->orWhere('products.sku', 'like', '%' . $v . '%');
                        }
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                // Compact warning indicator: ⛔ blocking | ⚠ info | — none
                Tables\Columns\TextColumn::make('warning_level')
                    ->label('⚠')
                    ->getStateUsing(function ($record) {
                        $o = $record->seoOverride;
                        if (!$o) return null;
                        if ($o->has_blocking_warnings) return '⛔';
                        $warnings = is_array($o->ai_warnings) ? array_filter($o->ai_warnings) : [];
                        return !empty($warnings) ? '⚠' : null;
                    })
                    ->placeholder('—')
                    ->color(fn ($state) => match($state) {
                        '⛔' => 'danger',
                        '⚠' => 'warning',
                        default => null,
                    })
                    ->tooltip(fn ($state) => match($state) {
                        '⛔' => 'Блокирующие предупреждения — публикация запрещена',
                        '⚠' => 'Есть информационные предупреждения',
                        default => 'Нет предупреждений',
                    }),

                // Combined workflow status badge
                Tables\Columns\BadgeColumn::make('seo_workflow')
                    ->label('SEO')
                    ->getStateUsing(function ($record) {
                        $o = $record->seoOverride;
                        if (!$o) return 'auto';
                        return match($o->status) {
                            'published'        => 'published',
                            'pending_approval' => 'pending',
                            'approved'         => 'approved',
                            default            => 'draft',
                        };
                    })
                    ->colors([
                        'success' => 'published',
                        'warning' => 'pending',
                        'info'    => 'approved',
                        'gray'    => ['auto', 'draft'],
                    ])
                    ->formatStateUsing(fn ($state) => match($state) {
                        'published' => 'Опубл.',
                        'pending'   => 'На согл.',
                        'approved'  => 'Согл.',
                        'draft'     => 'Черновик',
                        default     => 'Авто',
                    }),

                // ── Toggleable detail columns (hidden by default) ──────────────
                Tables\Columns\TextColumn::make('seoOverride.seo_title')
                    ->label('Meta Title')
                    ->limit(55)
                    ->placeholder('авто')
                    ->tooltip(fn ($record) => $record->seoOverride?->seo_title)
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('seoOverride.meta_description')
                    ->label('Meta Description')
                    ->limit(60)
                    ->placeholder('авто')
                    ->tooltip(fn ($record) => $record->seoOverride?->meta_description)
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('seoOverride.h1')
                    ->label('H1 текст')
                    ->limit(45)
                    ->placeholder('авто')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('brand')
                    ->label('Бренд')
                    ->searchable()
                    ->limit(20)
                    ->formatStateUsing(fn ($state) => $state === 'No brand' ? '—' : ($state ?? '—'))
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\IconColumn::make('seoOverride.ai_generated')
                    ->label('AI')
                    ->boolean()
                    ->trueColor('primary')
                    ->trueIcon('heroicon-o-sparkles')
                    ->falseIcon('heroicon-o-minus')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('seoOverride.updated_at')
                    ->label('Изменено')
                    ->dateTime('d.m.y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('name')
            ->paginationPageOptions([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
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
                            'partial'  => $query->whereHas('seoOverride', fn ($q) =>
                                $q->where(fn ($inner) =>
                                    $inner->where(fn ($x) => $x->whereNotNull('seo_title')->where('seo_title', '!=', ''))
                                          ->orWhere(fn ($x) => $x->whereNotNull('meta_description')->where('meta_description', '!=', ''))
                                          ->orWhere(fn ($x) => $x->whereNotNull('h1')->where('h1', '!=', ''))
                                )
                            ),
                            'missing'  => $query->whereDoesntHave('seoOverride'),
                            default    => $query,
                        };
                    }),

                SelectFilter::make('seo_workflow_status')
                    ->label('Рабочий статус')
                    ->options([
                        'draft'            => 'Черновик',
                        'pending_approval' => 'Ожидает согласования',
                        'approved'         => 'Согласовано',
                        'published'        => 'Опубликовано',
                    ])
                    ->query(function (Builder $query, array $data) {
                        $value = $data['value'] ?? null;
                        if (!$value) return $query;
                        return $query->whereHas('seoOverride', fn ($q) => $q->where('status', $value));
                    }),

                SelectFilter::make('ai_generated')
                    ->label('AI генерация')
                    ->options([
                        '1' => 'Сгенерировано AI',
                        '0' => 'Написано вручную',
                    ])
                    ->query(function (Builder $query, array $data) {
                        $val = $data['value'] ?? null;
                        if ($val === '1') {
                            return $query->whereHas('seoOverride', fn ($q) => $q->where('ai_generated', true));
                        }
                        if ($val === '0') {
                            return $query->whereHas('seoOverride', fn ($q) => $q->where('ai_generated', false));
                        }
                        return $query;
                    }),

                SelectFilter::make('source')
                    ->label('Источник товара')
                    ->options([
                        'feed'   => 'Из фида',
                        'manual' => 'Ручные',
                    ]),

                SelectFilter::make('warnings')
                    ->label('Предупреждения')
                    ->options([
                        'blocking' => 'Блокирующие (нельзя публиковать)',
                        'any'      => 'Любые предупреждения',
                        'none'     => 'Без предупреждений',
                    ])
                    ->query(function (Builder $query, array $data) {
                        return match($data['value'] ?? null) {
                            'blocking' => $query->whereHas('seoOverride',
                                fn ($q) => $q->where('has_blocking_warnings', true)
                            ),
                            // Exclude NULL and empty JSON arrays/strings — a real warning must have content
                            'any'      => $query->whereHas('seoOverride', fn ($q) =>
                                $q->whereNotNull('ai_warnings')
                                  ->whereNotIn('ai_warnings', ['null', '[]', '""', ''])
                            ),
                            'none'     => $query->whereHas('seoOverride', fn ($q) =>
                                $q->where('has_blocking_warnings', false)
                                  ->where(fn ($x) =>
                                      $x->whereNull('ai_warnings')
                                        ->orWhereIn('ai_warnings', ['null', '[]', '""', ''])
                                  )
                            ),
                            default    => $query,
                        };
                    }),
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
                BulkAction::make('generate_seo_bulk')
                    ->label('Сгенерировать SEO выбранных')
                    ->icon('heroicon-o-sparkles')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalHeading('Запустить AI генерацию SEO?')
                    ->modalDescription('Для каждого выбранного товара будет поставлена задача в очередь. Результаты появятся в статусе "Черновик".')
                    ->action(function ($records) {
                        $count = 0;
                        foreach ($records as $record) {
                            if (GenerateProductSeoJob::enqueue($record->sku, false)) {
                                $count++;
                            }
                        }
                        \Filament\Notifications\Notification::make()
                            ->title("Поставлено в очередь: {$count} товаров")
                            ->body('Результаты появятся в колонке "Статус" через несколько минут.')
                            ->success()
                            ->send();
                    }),

                BulkAction::make('approve_seo')
                    ->label('Согласовать выбранные')
                    ->icon('heroicon-o-check-badge')
                    ->color('info')
                    ->requiresConfirmation()
                    ->modalHeading('Согласовать SEO?')
                    ->modalDescription('Статус выбранных черновиков изменится на «Согласовано». Опубликованные не затрагиваются.')
                    ->action(function ($records) {
                        $count = 0;
                        foreach ($records as $record) {
                            $override = $record->seoOverride;
                            if ($override && in_array($override->status, ['draft', 'pending_approval'])) {
                                $override->update([
                                    'status'      => 'approved',
                                    'approved_by' => auth()->user()?->email,
                                    'approved_at' => now(),
                                ]);
                                $count++;
                            }
                        }
                        Notification::make()
                            ->title("Согласовано: {$count} товаров")
                            ->success()
                            ->send();
                    }),

                BulkAction::make('publish_seo')
                    ->label('Опубликовать выбранные')
                    ->icon('heroicon-o-globe-alt')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Опубликовать SEO?')
                    ->modalDescription('Черновики и согласованные SEO будут опубликованы. Пустые записи пропускаются.')
                    ->action(function ($records) {
                        $seoGen   = app(SeoGenerationService::class);
                        $published = 0;
                        $skipped   = 0;
                        $blocked   = 0;
                        $errors    = [];
                        foreach ($records as $record) {
                            $override = $record->seoOverride;
                            if (!$override || !$override->isPartial()) {
                                $skipped++;
                                continue;
                            }
                            if ($override->status === 'published') {
                                $skipped++;
                                continue;
                            }
                            // Block publication when AI detected a factual contradiction
                            if ($override->has_blocking_warnings) {
                                $blocked++;
                                continue;
                            }
                            try {
                                $seoGen->publishSku($record->sku, auth()->user()?->email);
                                $published++;
                            } catch (\Throwable $e) {
                                $errors[] = $record->sku . ': ' . $e->getMessage();
                            }
                        }
                        $body = "Опубликовано: {$published}";
                        if ($blocked) {
                            $body .= " · Заблокировано (противоречия): {$blocked}";
                        }
                        if ($skipped) {
                            $body .= " · Пропущено: {$skipped}";
                        }
                        if ($errors) {
                            $body .= ' · Ошибки: ' . implode(', ', array_slice($errors, 0, 3));
                        }
                        Notification::make()
                            ->title($errors ? 'Публикация завершена с ошибками' : ($blocked ? 'Публикация: часть товаров заблокирована' : 'Публикация выполнена'))
                            ->body($body)
                            ->color($errors ? 'warning' : ($blocked ? 'warning' : 'success'))
                            ->send();
                    }),

                BulkAction::make('reset_seo')
                    ->label('Сбросить индивидуальное SEO')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Удалить индивидуальное SEO?')
                    ->modalDescription('Выбранные товары вернутся к автоматическому SEO на основе названия.')
                    ->action(function ($records) {
                        foreach ($records as $record) {
                            ProductSeoOverride::where('sku', $record->sku)->delete();
                        }
                    }),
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
