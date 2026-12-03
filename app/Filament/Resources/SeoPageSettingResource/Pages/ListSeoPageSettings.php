<?php

namespace App\Filament\Resources\SeoPageSettingResource\Pages;

use App\Filament\Resources\SeoPageSettingResource;
use Filament\Resources\Pages\ListRecords;

class ListSeoPageSettings extends ListRecords
{
    protected static string $resource = SeoPageSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
