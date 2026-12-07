<?php

namespace App\Filament\Resources\ExpenseResource\Pages;

use App\Filament\Resources\ExpenseResource;
use App\Models\StockMovement;
use App\Services\ExpenseService;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditExpense extends EditRecord
{
    protected static string $resource = ExpenseResource::class;

    /** @var array<int, array<string, mixed>> */
    protected array $warehouseItems = [];

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['warehouse_items'] = $this->getRecord()
            ->stockMovements()
            ->with('item')
            ->get()
            // Show the line the way it was entered (2 boxes × 30), not as 60 pieces —
            // unless the item no longer has a pack, then fall back to plain units.
            ->map(fn (StockMovement $movement): array => $movement->pack_quantity !== null
                && $movement->item?->hasPurchasePack()
                ? [
                    'inventory_item_id' => $movement->inventory_item_id,
                    'buy_by' => 'pack',
                    'quantity' => $movement->pack_quantity,
                    'units_per_pack' => $movement->units_per_pack,
                    'cost' => $movement->cost,
                ]
                : [
                    'inventory_item_id' => $movement->inventory_item_id,
                    'buy_by' => 'unit',
                    'quantity' => $movement->quantity,
                    'units_per_pack' => null,
                    'cost' => $movement->cost,
                ])
            ->all();

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Repeater lines are not an expenses column: they become stock movements.
        $this->warehouseItems = $data['warehouse_items'] ?? [];
        unset($data['warehouse_items']);

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(ExpenseService::class)->update($record, $data, $this->warehouseItems);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
