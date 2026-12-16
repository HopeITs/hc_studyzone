<?php

use App\Enums\Roles;
use App\Enums\StockMovementType;
use App\Filament\Resources\InventoryItemResource;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Models\User;

it('purchase increases stock and updates purchase metadata', function () {
    $center = testCenter();
    $user = User::factory()->create();

    $item = InventoryItem::factory()->create([
        'center_id' => $center->id,
        'user_id' => $user->id,
        'supplier' => 'مورد قديم',
        'last_purchase_date' => null,
    ]);

    $base = ['center_id' => $center->id, 'user_id' => $user->id, 'inventory_item_id' => $item->id];

    StockMovement::factory()->create($base + ['quantity' => 4]);
    StockMovement::factory()->sale(1)->create($base);

    $movement = $item->recordPurchase(10, 500, 'مورد جديد', null, $user->id);

    expect($movement->type)->toBe(StockMovementType::Purchase)
        ->and($movement->quantity)->toBe(10)
        ->and($movement->cost)->toBe(500);

    $item->refresh();

    expect($item->current_stock)->toBe(13)
        ->and($item->last_purchase_date->isToday())->toBeTrue()
        ->and($item->purchase_cost)->toBe(50)
        ->and($item->supplier)->toBe('مورد جديد');
});

it('count adjustment records the signed difference', function () {
    $center = testCenter();
    $user = User::factory()->create();

    $item = InventoryItem::factory()->create([
        'center_id' => $center->id,
        'user_id' => $user->id,
    ]);

    StockMovement::factory()->create([
        'center_id' => $center->id,
        'user_id' => $user->id,
        'inventory_item_id' => $item->id,
        'quantity' => 10,
    ]);

    // Counted less than recorded: negative adjustment.
    $movement = $item->recordCountAdjustment(7, 'جرد', $user->id);

    expect($movement->type)->toBe(StockMovementType::Adjustment)
        ->and($movement->quantity)->toBe(-3)
        ->and($movement->note)->toBe('جرد')
        ->and($item->refresh()->current_stock)->toBe(7);

    // Counted more than recorded: positive adjustment.
    $movement = $item->recordCountAdjustment(12, 'جرد ثاني', $user->id);

    expect($movement->quantity)->toBe(5)
        ->and($item->refresh()->current_stock)->toBe(12);
});

it('count adjustment with no difference creates no movement', function () {
    $center = testCenter();
    $user = User::factory()->create();

    $item = InventoryItem::factory()->create([
        'center_id' => $center->id,
        'user_id' => $user->id,
    ]);

    StockMovement::factory()->create([
        'center_id' => $center->id,
        'user_id' => $user->id,
        'inventory_item_id' => $item->id,
        'quantity' => 5,
    ]);

    $movement = $item->recordCountAdjustment(5, 'جرد مطابق', $user->id);

    expect($movement)->toBeNull()
        ->and($item->movements()->count())->toBe(1);
});

it('center admin only sees own center items', function () {
    $centerA = testCenter();
    $centerB = testCenter();

    $itemA = InventoryItem::factory()->create(['center_id' => $centerA->id]);
    $itemB = InventoryItem::factory()->create(['center_id' => $centerB->id]);

    $centerAdmin = User::factory()->create([
        'role' => Roles::CenterAdmin(),
        'center_id' => $centerA->id,
    ]);

    $this->actingAs($centerAdmin);

    $ids = InventoryItemResource::getEloquentQuery()->pluck('id');

    expect($ids)->toContain($itemA->id)
        ->not->toContain($itemB->id);

    $generalAdmin = User::factory()->create(['role' => Roles::GeneralAdmin()]);

    $this->actingAs($generalAdmin);

    $ids = InventoryItemResource::getEloquentQuery()->pluck('id');

    expect($ids)->toContain($itemA->id)
        ->toContain($itemB->id);
});

it('purchase by the box records pieces and keeps the box snapshot', function () {
    $center = testCenter();
    $user = User::factory()->create();

    $item = InventoryItem::factory()->create([
        'center_id' => $center->id,
        'user_id' => $user->id,
        'unit' => 'piece',
        'purchase_unit' => 'box',
        'units_per_purchase' => 30,
    ]);

    expect($item->hasPurchasePack())->toBeTrue();

    // 2 boxes of 30 for 2,000 in total.
    $line = $item->purchaseLine(2, true);
    $movement = $item->recordPurchase($line['quantity'], 2000, null, null, $user->id, $line['pack_quantity'], $line['units_per_pack']);

    expect($movement->quantity)->toBe(60)
        ->and($movement->pack_quantity)->toBe(2)
        ->and($movement->units_per_pack)->toBe(30);

    $item->refresh();

    expect($item->current_stock)->toBe(60)
        ->and($item->purchase_cost)->toBe(33)
        ->and($item->stockInPacks(65))->toBe('2 '.__('inventory.units.box').' + 5 '.__('inventory.units.piece'));
});

it('a one-off pack size overrides the item without changing it', function () {
    $item = InventoryItem::factory()->create([
        'center_id' => testCenter()->id,
        'unit' => 'piece',
        'purchase_unit' => 'box',
        'units_per_purchase' => 30,
    ]);

    expect($item->purchaseLine(3, true, 24)['quantity'])->toBe(72)
        ->and($item->purchaseLine(5, false)['quantity'])->toBe(5)
        ->and($item->refresh()->units_per_purchase)->toBe(30);
});

it('an item bought in its own unit has no pack', function () {
    $item = InventoryItem::factory()->create([
        'center_id' => testCenter()->id,
        'unit' => 'piece',
        'purchase_unit' => null,
        'units_per_purchase' => 1,
    ]);

    expect($item->hasPurchasePack())->toBeFalse()
        ->and($item->stockInPacks(40))->toBeNull();
});

it('creating an item with boxes bought now records the first purchase', function () {
    $center = testCenter();
    $admin = User::factory()->create(['role' => Roles::GeneralAdmin()]);
    $this->actingAs($admin);
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));

    Livewire\Livewire::test(InventoryItemResource\Pages\CreateInventoryItem::class)
        ->fillForm([
            'name' => '3 ب 1',
            'category' => 'مشروبات ساخنة',
            'center_id' => $center->id,
            'unit' => 'piece',
            'purchase_unit' => 'box',
            'units_per_purchase' => 30,
            'sale_price' => 50,
            'min_stock_threshold' => 10,
            'opening_buy_by' => 'pack',
            'opening_quantity' => 2,
            'opening_price_mode' => 'each',
            'opening_cost' => 600,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $item = InventoryItem::where('name', '3 ب 1')->firstOrFail();
    $movement = $item->movements()->firstOrFail();

    expect($item->units_per_purchase)->toBe(30)
        ->and($item->current_stock)->toBe(60)
        ->and($movement->pack_quantity)->toBe(2)
        ->and($movement->cost)->toBe(1200)
        ->and($item->purchase_cost)->toBe(20);
});

it('creating an item without a bought-now quantity records no movement', function () {
    $center = testCenter();
    $admin = User::factory()->create(['role' => Roles::GeneralAdmin()]);
    $this->actingAs($admin);
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));

    Livewire\Livewire::test(InventoryItemResource\Pages\CreateInventoryItem::class)
        ->fillForm([
            'name' => 'شاي',
            'category' => 'مشروبات ساخنة',
            'center_id' => $center->id,
            'unit' => 'piece',
            'min_stock_threshold' => 0,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(InventoryItem::where('name', 'شاي')->firstOrFail()->movements()->count())->toBe(0);
});
