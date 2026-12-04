<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SeoPageSettingResource\Pages;
use App\Models\SeoPageSetting;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Actions\EditAction;
use Filament\Tables;
use Filament\Tables\Table;

class SeoPageSettingResource extends Resource
{
    protected static ?string $model       = SeoPageSetting::class;
    protected static ?string $label       = 'SEO страницы';
    protected static ?string $pluralLabel = 'SEO страниц';
    protected static ?string $slug        = 'seo-page-settings';
    protected static ?int    $navigationSort = 4;

    public static function getNavigationIcon(): string|\BackedEnum|\Illuminate\Contracts\Support\Htmlable|null
    {
        return 'heroicon-o-document-text';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('page_key')
                    ->label('Страница')
                    ->formatStateUsing(fn ($state) => match($state) {
                        'home'     => 'Главная (/)',
                        'catalog'  => 'Каталог (/catalog)',
                        'about'    => 'О компании (/about)',
                        'contacts' => 'Контакты (/contacts)',
                        'delivery' => 'Доставка и оплата (/delivery-payment)',
                        default    => $state,
                    }),

                Tables\Columns\TextColumn::make('seo_title')
                    ->label('Meta Title')
                    ->limit(50)
                    ->placeholder('не задан'),

                Tables\Columns\TextColumn::make('meta_description')
                    ->label('Meta Description')
                    ->limit(60)
                    ->placeholder('не задана'),

                Tables\Columns\TextColumn::make('updated_at')
                    ->label('Изменено')
                    ->dateTime('d.m.y H:i')
                    ->sortable(),
            ])
            ->actions([
                EditAction::make(),
            ])
            ->bulkActions([]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('SEO настройки')
                    ->schema([
                        TextInput::make('seo_title')
                            ->label('Meta Title')
                            ->maxLength(255)
                            ->helperText('Рекомендуется 50–70 символов.'),

                        Textarea::make('meta_description')
                            ->label('Meta Description')
                            ->maxLength(500)
                            ->rows(3)
                            ->helperText('Рекомендуется 120–160 символов.'),

                        TextInput::make('h1')
                            ->label('H1 заголовок')
                            ->maxLength(255),

                        Textarea::make('intro_text')
                            ->label('Вводный текст страницы')
                            ->rows(5)
                            ->maxLength(5000)
                            ->helperText('Используется для расширенного SEO-текста на странице.'),
                    ])
                    ->columns(1),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSeoPageSettings::route('/'),
            'edit'  => Pages\EditSeoPageSetting::route('/{record}/edit'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return false;
    }
}
