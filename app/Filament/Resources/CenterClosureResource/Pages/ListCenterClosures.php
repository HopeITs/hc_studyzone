<?php

declare(strict_types=1);

namespace App\Filament\Resources\CenterClosureResource\Pages;

use App\Filament\Resources\CenterClosureResource;
use App\Models\CenterClosure;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCenterClosures extends ListRecords
{
    protected static string $resource = CenterClosureResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->createAnother(false)
                ->modalDescription(__('general.center_closures.help'))
                ->using(fn (array $data): CenterClosure => CenterClosureResource::reportingErrors(fn (): CenterClosure => CenterClosure::store($data))),
        ];
    }
}
