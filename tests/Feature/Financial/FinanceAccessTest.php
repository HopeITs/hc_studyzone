<?php

use App\Enums\ExpenseType;
use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Filament\Pages\FinancialReport;
use App\Filament\Pages\PointOfSale;
use App\Filament\Resources\CashShiftResource;
use App\Filament\Resources\ExpenseResource;
use App\Filament\Resources\ExpenseResource\Pages\CreateExpense;
use App\Filament\Resources\InventoryItemResource;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\UserResource\Pages\ManageUserPermissions;
use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Widgets\Finance\FinanceStatsOverview;
use App\Filament\Widgets\Finance\RevenueChart;
use App\Filament\Widgets\Finance\SalesByCategoryChart;
use App\Models\Center;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\FinanceAccess;
use Filament\Facades\Filament;
use Livewire\Livewire;

function userWithRole(Roles $role): User
{
    $center = testCenter();

    return User::factory()->create([
        'role' => $role->value,
        'city_id' => $center->city_id,
        'center_id' => $center->id,
    ]);
}

dataset('roles without finance access', [
    'meal admin' => [Roles::MealAdmin],
    'observer' => [Roles::Observer],
]);

it('lets a general administrator grant scoped point of sale access from the permissions editor', function (): void {
    $manager = userWithRole(Roles::CityAdmin);
    $foreignCenter = testCenter();
    $this->actingAs($manager);
    expect(PointOfSale::canAccess())->toBeFalse();

    $this->actingAs(userWithRole(Roles::GeneralAdmin));
    Livewire::test(ManageUserPermissions::class, ['record' => $manager->getKey()])
        ->call('toggle', 'open_point_of_sale')
        ->call('toggle', 'print_invoice')
        ->call('save')
        ->assertHasNoErrors();

    $this->actingAs($manager->fresh());
    expect(PointOfSale::canAccess())->toBeTrue()
        ->and(FinanceAccess::permits(UserPermission::CollectInvoice))->toBeFalse();

    $invoice = Invoice::factory()->create(['center_id' => $manager->center_id]);
    $foreignInvoice = Invoice::factory()->create(['center_id' => $foreignCenter->id]);
    expect(InvoiceResource::canView($invoice))->toBeTrue()
        ->and(InvoiceResource::canView($foreignInvoice))->toBeFalse();
    $this->get(route('pos.invoice.print', $invoice))->assertForbidden();

    Livewire::test(PointOfSale::class)
        ->set('centerId', $foreignCenter->id)
        ->assertDontSee($foreignCenter->name)
        ->call('collect')
        ->assertForbidden();

    $this->actingAs(userWithRole(Roles::GeneralAdmin));
    Livewire::test(ManageUserPermissions::class, ['record' => $manager->getKey()])
        ->call('applyPreset', 'inherit')
        ->call('toggle', 'open_point_of_sale')
        ->call('toggle', 'save_unpaid_invoice')
        ->call('save')
        ->assertHasNoErrors();

    $item = InventoryItem::factory()->create(['center_id' => $manager->center_id, 'sale_price' => 100]);
    StockMovement::factory()->create([
        'center_id' => $manager->center_id,
        'inventory_item_id' => $item->id,
        'quantity' => 3,
    ]);
    $this->actingAs($manager->fresh());
    Livewire::test(PointOfSale::class)
        ->set('centerId', $manager->center_id)
        ->call('addToCart', 'i-'.$item->id)
        ->call('saveUnpaid')
        ->assertActionMounted('confirmNoEntry')
        ->call('callMountedAction')
        ->assertHasNoErrors();

    expect(Invoice::query()->where('center_id', $manager->center_id)->count())->toBe(2);
});

it('lets the general admin through the finance gate', function () {
    expect(FinanceAccess::allowed(userWithRole(Roles::GeneralAdmin)))->toBeTrue();
});

it('refuses every other role at the finance gate', function (Roles $role) {
    expect(FinanceAccess::allowed(userWithRole($role)))->toBeFalse();
})->with('roles without finance access');

it('hides every finance resource, page and widget from roles without finance access', function (Roles $role) {
    $this->actingAs(userWithRole($role));

    expect(InvoiceResource::canViewAny())->toBeFalse()
        ->and(ExpenseResource::canViewAny())->toBeFalse()
        ->and(InventoryItemResource::canViewAny())->toBeFalse()
        ->and(CashShiftResource::canViewAny())->toBeFalse()
        ->and(InvoiceResource::canCreate())->toBeFalse()
        ->and(ExpenseResource::canCreate())->toBeFalse()
        ->and(InventoryItemResource::canCreate())->toBeFalse()
        ->and(PointOfSale::canAccess())->toBeFalse()
        ->and(FinancialReport::canAccess())->toBeFalse()
        ->and(FinanceStatsOverview::canView())->toBeFalse()
        ->and(RevenueChart::canView())->toBeFalse()
        ->and(SalesByCategoryChart::canView())->toBeFalse();
})->with('roles without finance access');

it('keeps every finance screen open for the general admin', function () {
    $this->actingAs(userWithRole(Roles::GeneralAdmin));

    expect(InvoiceResource::canViewAny())->toBeTrue()
        ->and(ExpenseResource::canViewAny())->toBeTrue()
        ->and(InventoryItemResource::canViewAny())->toBeTrue()
        ->and(CashShiftResource::canViewAny())->toBeTrue()
        ->and(PointOfSale::canAccess())->toBeTrue()
        ->and(FinancialReport::canAccess())->toBeTrue()
        ->and(FinanceStatsOverview::canView())->toBeTrue();
});

it('refuses invoice print and shift print routes to roles without finance access', function (Roles $role) {
    $user = userWithRole($role);
    $invoice = Invoice::factory()->create(['center_id' => $user->center_id]);
    $shift = openShift($user->center);

    $this->actingAs($user)
        ->get(route('pos.invoice.print', $invoice))
        ->assertForbidden();

    $this->actingAs($user)
        ->get(route('cash-shifts.print', $shift))
        ->assertForbidden();
})->with('roles without finance access');

it('lets a center admin sell, run shifts and stock their own center only', function () {
    $own = testCenter();
    $sibling = Center::factory()->create(['city_id' => $own->city_id]);
    $manager = User::factory()->create(['role' => Roles::CenterAdmin(), 'city_id' => $own->city_id, 'center_id' => $own->id]);
    $this->actingAs($manager);

    expect(FinanceAccess::allowed())->toBeTrue()
        ->and(PointOfSale::canAccess())->toBeTrue()
        ->and(InvoiceResource::canViewAny())->toBeTrue()
        ->and(CashShiftResource::canViewAny())->toBeTrue()
        ->and(InventoryItemResource::canCreate())->toBeTrue()
        ->and(FinanceAccess::permits(UserPermission::OpenShift))->toBeTrue()
        ->and(FinanceAccess::permits(UserPermission::CloseShift))->toBeTrue()
        ->and(FinanceAccess::permits(UserPermission::RecordInventoryPurchase))->toBeTrue()
        ->and(FinanceAccess::permits(UserPermission::CancelInvoice))->toBeFalse()
        ->and(ExpenseResource::canViewAny())->toBeFalse()
        ->and(FinanceAccess::centerQuery($manager)->pluck('id')->all())->toBe([$own->id])
        ->and(FinanceAccess::canUseCenter($manager, $sibling->id))->toBeFalse();

    $invoice = Invoice::factory()->create(['center_id' => $own->id]);
    $siblingInvoice = Invoice::factory()->create(['center_id' => $sibling->id]);

    expect(InvoiceResource::getEloquentQuery()->pluck('id')->all())->toBe([$invoice->id])
        ->and(InvoiceResource::canView($siblingInvoice))->toBeFalse();
    $this->get(route('pos.invoice.print', $invoice))->assertOk();
    $this->get(route('pos.invoice.print', $siblingInvoice))->assertForbidden();

    $item = InventoryItem::factory()->create(['center_id' => $own->id, 'sale_price' => 100]);
    StockMovement::factory()->create(['center_id' => $own->id, 'inventory_item_id' => $item->id, 'quantity' => 3]);
    openShift($own);

    // The client-writable centerId is ignored: the sale lands in the manager's center.
    Livewire::test(PointOfSale::class)
        ->set('centerId', $sibling->id)
        ->assertDontSee($sibling->name)
        ->call('addToCart', 'i-'.$item->id)
        ->call('saveUnpaid')
        ->assertActionMounted('confirmNoEntry')
        ->call('callMountedAction')
        ->assertHasNoErrors();

    expect(Invoice::query()->where('center_id', $own->id)->count())->toBe(2)
        ->and(Invoice::query()->where('center_id', $sibling->id)->count())->toBe(1);
});

it('lets a cashier sell and run shifts at their own center only', function () {
    $own = testCenter();
    $other = testCenter();
    $cashier = User::factory()->create(['role' => Roles::Cashier(), 'city_id' => $own->city_id, 'center_id' => $own->id]);
    $this->actingAs($cashier);

    expect(PointOfSale::canAccess())->toBeTrue()
        ->and(FinanceAccess::permits(UserPermission::OpenShift))->toBeTrue()
        ->and(FinanceAccess::permits(UserPermission::CancelInvoice))->toBeFalse()
        ->and(InventoryItemResource::canCreate())->toBeFalse()
        ->and(FinanceAccess::centerQuery($cashier)->pluck('id')->all())->toBe([$own->id])
        ->and(FinanceAccess::canUseCenter($cashier, $other->id))->toBeFalse();

    $foreignInvoice = Invoice::factory()->create(['center_id' => $other->id]);
    expect(InvoiceResource::canView($foreignInvoice))->toBeFalse();
    $this->get(route('pos.invoice.print', $foreignInvoice))->assertForbidden();
});

it('lets the general admin print an invoice', function () {
    $admin = userWithRole(Roles::GeneralAdmin);
    $invoice = Invoice::factory()->create(['center_id' => $admin->center_id]);

    $this->actingAs($admin)
        ->get(route('pos.invoice.print', $invoice))
        ->assertOk();
});

it('lets a city admin view finance and create expenses and invoices within their city', function () {
    $own = testCenter();
    $second = Center::factory()->create(['city_id' => $own->city_id]);
    $foreign = testCenter();
    $admin = User::factory()->create(['role' => Roles::CityAdmin(), 'city_id' => $own->city_id]);

    $this->actingAs($admin);

    expect(FinanceAccess::allowed())->toBeTrue()
        ->and(InvoiceResource::canViewAny())->toBeTrue()
        ->and(ExpenseResource::canViewAny())->toBeTrue()
        ->and(InventoryItemResource::canViewAny())->toBeTrue()
        ->and(CashShiftResource::canViewAny())->toBeTrue()
        ->and(FinancialReport::canAccess())->toBeTrue()
        ->and(FinanceStatsOverview::canView())->toBeTrue()
        ->and(InvoiceResource::canCreate())->toBeTrue()
        ->and(ExpenseResource::canCreate())->toBeTrue()
        ->and(InventoryItemResource::canCreate())->toBeFalse()
        ->and(PointOfSale::canAccess())->toBeFalse();

    $invoice = Invoice::factory()->create(['center_id' => $second->id]);
    $foreignInvoice = Invoice::factory()->create(['center_id' => $foreign->id]);

    expect(InvoiceResource::getEloquentQuery()->pluck('id')->all())->toBe([$invoice->id])
        ->and(InvoiceResource::canEdit($invoice))->toBeFalse();

    $this->get(route('pos.invoice.print', $invoice))->assertOk();
    $this->get(route('pos.invoice.print', $foreignInvoice))->assertForbidden();
});

it('saves entries for a center in the city and rejects a submitted foreign center', function () {
    $own = testCenter();
    $foreign = testCenter();
    openShift($own);
    openShift($foreign);
    $item = InventoryItem::factory()->create(['center_id' => $own->id]);

    $admin = User::factory()->create(['role' => Roles::CityAdmin(), 'city_id' => $own->city_id]);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $expense = [
        'type' => ExpenseType::Operations->value,
        'payee' => 'Test payee',
        'amount' => 100,
        'date' => today()->toDateString(),
    ];

    Livewire::test(CreateExpense::class)
        ->fillForm(['center_id' => $foreign->id] + $expense)
        ->call('create')
        ->assertHasFormErrors(['center_id']);

    Livewire::test(CreateExpense::class)
        ->fillForm(['center_id' => $own->id] + $expense)
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = [
        'beneficiary_name' => 'Test beneficiary',
        'items' => [['kind' => 'inventory', 'inventory_item_id' => $item->id, 'quantity' => 1, 'unit_price' => $item->sale_price]],
    ];

    Livewire::test(CreateInvoice::class)
        ->fillForm(['center_id' => $foreign->id] + $invoice)
        ->call('create')
        ->assertHasFormErrors(['center_id']);

    Livewire::test(CreateInvoice::class)
        ->fillForm(['center_id' => $own->id] + $invoice)
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Expense::query()->pluck('center_id')->all())->toBe([$own->id])
        ->and(Invoice::query()->pluck('center_id')->all())->toBe([$own->id]);
});
