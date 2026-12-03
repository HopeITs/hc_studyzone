<?php

namespace App\Filament\Resources\ServiceResource\Pages;

use App\Enums\Roles;
use App\Filament\Resources\ServiceResource;
use App\Models\Center;
use Filament\Resources\Pages\CreateRecord;

class CreateService extends CreateRecord
{
    protected static string $resource = ServiceResource::class;

    protected function afterCreate(): void
    {
        $record = $this->record;
        $initialPrice = $this->data['initial_price'] ?? null;

        if ($initialPrice && is_numeric($initialPrice)) {
            // A city or center admin only prices centers they manage.
            $user = auth()->user();
            $centers = Center::where('is_active', true)
                ->when($user->role === Roles::CityAdmin(), fn ($q) => $q->where('city_id', $user->city_id))
                ->when($user->role === Roles::CenterAdmin(), fn ($q) => $q->whereKey($user->center_id))
                ->get();

            foreach ($centers as $center) {
                $record->centerPrices()->create([
                    'center_id' => $center->id,
                    'price' => $initialPrice,
                    'is_active' => true,
                ]);
            }
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
