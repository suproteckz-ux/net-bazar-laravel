<?php

namespace App\Filament\Resources\SeoGenerationBatchResource\Pages;

use App\Filament\Resources\SeoGenerationBatchResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

class ListSeoGenerationBatches extends ListRecords
{
    protected static string $resource = SeoGenerationBatchResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
