<?php

namespace App\Filament\Resources\SeoPageSettingResource\Pages;

use App\Filament\Resources\SeoPageSettingResource;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;

class EditSeoPageSetting extends EditRecord
{
    protected static string $resource = SeoPageSettingResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
