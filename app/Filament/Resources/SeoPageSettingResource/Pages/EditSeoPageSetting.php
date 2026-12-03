<?php

namespace App\Filament\Resources\SeoPageSettingResource\Pages;

use App\Filament\Resources\SeoPageSettingResource;
use Filament\Resources\Pages\EditRecord;

class EditSeoPageSetting extends EditRecord
{
    protected static string $resource = SeoPageSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
