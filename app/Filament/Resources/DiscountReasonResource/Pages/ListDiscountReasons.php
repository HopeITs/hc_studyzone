<?php

declare(strict_types=1);

namespace App\Filament\Resources\DiscountReasonResource\Pages;

use App\Filament\Resources\DiscountReasonResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDiscountReasons extends ListRecords
{
    protected static string $resource = DiscountReasonResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
