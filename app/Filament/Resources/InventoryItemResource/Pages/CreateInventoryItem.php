<?php

namespace App\Filament\Resources\InventoryItemResource\Pages;

use App\Enums\Roles;
use App\Filament\Resources\InventoryItemResource;
use App\Models\InventoryItem;
use App\Support\FinanceAccess;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CreateInventoryItem extends CreateRecord
{
    protected static string $resource = InventoryItemResource::class;

    /** @var array{quantity: int, by_pack: bool, cost: int, price_mode: string} */
    protected array $openingPurchase = ['quantity' => 0, 'by_pack' => false, 'cost' => 0, 'price_mode' => 'total'];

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

        // The «bought now» fields are not item columns: they become a purchase movement.
        $this->openingPurchase = [
            'quantity' => (int) ($data['opening_quantity'] ?? 0),
            'by_pack' => ($data['opening_buy_by'] ?? 'pack') === 'pack',
            'cost' => (int) ($data['opening_cost'] ?? 0),
            'price_mode' => $data['opening_price_mode'] ?? 'total',
        ];

        unset($data['opening_quantity'], $data['opening_buy_by'], $data['opening_cost'], $data['opening_price_mode']);

        return $data;
    }

    protected function handleRecordCreation(array $data): Model
    {
        // Item and its first purchase are saved together, or not at all.
        return DB::transaction(function () use ($data): Model {
            /** @var InventoryItem $item */
            $item = parent::handleRecordCreation($data);

            $opening = $this->openingPurchase;

            // Creating an item and recording a purchase are separate permissions.
            if ($opening['quantity'] > 0 && InventoryItemResource::canRecordPurchase()) {
                $line = $item->purchaseLine($opening['quantity'], $opening['by_pack'] && $item->hasPurchasePack());

                $item->recordPurchase(
                    quantity: $line['quantity'],
                    cost: InventoryItemResource::purchaseTotal($opening['cost'], $opening['quantity'], $opening['price_mode']),
                    userId: Auth::id(),
                    packQuantity: $line['pack_quantity'],
                    unitsPerPack: $line['units_per_pack'],
                );
            }

            return $item;
        });
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
