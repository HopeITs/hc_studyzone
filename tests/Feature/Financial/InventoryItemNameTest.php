<?php

use App\Enums\InventoryCategory;
use App\Enums\Roles;
use App\Filament\Resources\InventoryItemResource\Pages\CreateInventoryItem;
use App\Filament\Resources\InventoryItemResource\Pages\EditInventoryItem;
use App\Models\InventoryItem;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create(['role' => Roles::GeneralAdmin()]));
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function createItemNamed(string $name, int $centerId)
{
    return Livewire::test(CreateInventoryItem::class)
        ->fillForm([
            'name' => $name,
            'center_id' => $centerId,
            'category' => InventoryCategory::HotDrinks->value,
            'unit' => 'piece',
            'min_stock_threshold' => 0,
        ])
        ->call('create');
}

it('refuses a new item whose name is already in the center', function (string $name, bool $active) {
    $center = testCenter();
    InventoryItem::factory()->create(['center_id' => $center->id, 'name' => 'قهوة إكسبرس', 'is_active' => $active]);

    createItemNamed($name, $center->id)->assertHasFormErrors(['name']);

    expect(InventoryItem::where('center_id', $center->id)->count())->toBe(1);
})->with([
    'same name' => ['قهوة إكسبرس', true],
    'extra spaces' => ['  قهوة   إكسبرس ', true],
    'other letter forms' => ['قهوه اكسبرس', true],
    'inactive item' => ['قهوة إكسبرس', false],
]);

it('allows the same name in another center', function () {
    InventoryItem::factory()->create(['center_id' => testCenter()->id, 'name' => 'شاي']);
    $other = testCenter();

    createItemNamed('شاي', $other->id)->assertHasNoFormErrors();

    expect(InventoryItem::where('center_id', $other->id)->count())->toBe(1);
});

it('refuses renaming an item to a taken name but keeps old duplicates editable', function () {
    $center = testCenter();
    $base = ['center_id' => $center->id, 'category' => InventoryCategory::HotDrinks->value, 'unit' => 'piece'];
    InventoryItem::factory()->create($base + ['name' => 'شاي']);
    $duplicate = InventoryItem::factory()->create($base + ['name' => 'شاي']);
    $coffee = InventoryItem::factory()->create($base + ['name' => 'قهوة']);

    Livewire::test(EditInventoryItem::class, ['record' => $coffee->getRouteKey()])
        ->fillForm(['name' => 'شاي'])
        ->call('save')
        ->assertHasFormErrors(['name']);

    Livewire::test(EditInventoryItem::class, ['record' => $duplicate->getRouteKey()])
        ->fillForm(['supplier' => 'مورد جديد'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($coffee->refresh()->name)->toBe('قهوة')
        ->and($duplicate->refresh()->supplier)->toBe('مورد جديد');
});
