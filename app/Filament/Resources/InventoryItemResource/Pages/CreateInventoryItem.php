<?php

namespace App\Filament\Resources\InventoryItemResource\Pages;

use App\Enums\Roles;
use App\Filament\Resources\InventoryItemResource;
use App\Support\FinanceAccess;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateInventoryItem extends CreateRecord
{
    protected static string $resource = InventoryItemResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = Auth::user();

        $data['user_id'] = $user->id;

        // A city admin picks a center inside their city; everyone else below
        // the general admin is forced to their own center.
        if ($user->role === Roles::CityAdmin()) {
            FinanceAccess::validateCityCenter($user, (int) ($data['center_id'] ?? 0));
        } elseif ($user->role !== Roles::GeneralAdmin()) {
            $data['center_id'] = $user->center_id;
        }

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
