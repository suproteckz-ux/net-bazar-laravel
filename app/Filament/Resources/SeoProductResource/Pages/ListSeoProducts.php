<?php

namespace App\Filament\Resources\SeoProductResource\Pages;

use App\Filament\Resources\SeoProductResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

class ListSeoProducts extends ListRecords
{
    protected static string $resource = SeoProductResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
