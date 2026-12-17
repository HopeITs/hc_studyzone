<?php

use App\Enums\InvoiceStatus;
use App\Enums\Roles;
use App\Enums\StockMovementType;
use App\Filament\Pages\PointOfSale;
use App\Filament\Resources\CashShiftResource\Pages\ListCashShifts;
use App\Models\CashShift;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\LockedMonth;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\PosService;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 16)->setTime(10, 30));

    $this->center = testCenter();
    $this->manager = User::factory()->create([
        'role' => Roles::CenterAdmin(),
        'city_id' => $this->center->city_id,
        'center_id' => $this->center->id,
    ]);
    $this->cashier = User::factory()->create([
        'role' => Roles::Cashier(),
        'city_id' => $this->center->city_id,
        'center_id' => $this->center->id,
    ]);

    $this->item = InventoryItem::factory()->create(['center_id' => $this->center->id, 'sale_price' => 50]);
    StockMovement::factory()->create([
        'center_id' => $this->center->id,
        'inventory_item_id' => $this->item->id,
        'quantity' => 20,
    ]);
});

function sellInto(?CashShift $backdated, int $centerId, int $itemId, int $userId, bool $collect = true): Invoice
{
    return app(PosService::class)->createInvoice(
        $centerId,
        [['inventory_item_id' => $itemId, 'quantity' => 2]],
        'زبون',
        null,
        0,
        null,
        $collect,
        $userId,
        backdatedShift: $backdated,
    );
}

it('opens a shift on a past day beside today\'s shift', function () {
    $today = CashShift::open($this->center->id, $this->manager->id, 0);
    $past = CashShift::open($this->center->id, $this->manager->id, 0, '2026-12-12');

    expect($today->is_backdated)->toBeFalse()
        ->and($past->is_backdated)->toBeTrue()
        ->and($past->opened_at->toDateString())->toBe('2026-12-12')
        ->and($past->created_at->toDateString())->toBe('2026-12-16')
        // Today's sales, expenses and entry fees never find the past shift.
        ->and(CashShift::openShiftForCenter($this->center->id)->id)->toBe($today->id)
        ->and(CashShift::openBackdatedShiftForCenter($this->center->id)->id)->toBe($past->id);
});

it('treats today as an ordinary shift', function () {
    $shift = CashShift::open($this->center->id, $this->manager->id, 0, today());

    expect($shift->is_backdated)->toBeFalse();
});

it('refuses a future day, a second backdated shift and a locked month', function () {
    expect(fn () => CashShift::open($this->center->id, $this->manager->id, 0, '2026-12-17'))
        ->toThrow(ValidationException::class);

    CashShift::open($this->center->id, $this->manager->id, 0, '2026-12-10');

    expect(fn () => CashShift::open($this->center->id, $this->manager->id, 0, '2026-12-11'))
        ->toThrow(ValidationException::class);

    LockedMonth::create(['year' => 2026, 'month' => 11, 'is_locked' => true, 'locked_at' => now()]);
    $other = testCenter();

    expect(fn () => CashShift::open($other->id, $this->manager->id, 0, '2026-11-28'))
        ->toThrow(ValidationException::class);
});

it('records a backdated sale on that day and into that shift only', function () {
    $today = CashShift::open($this->center->id, $this->manager->id, 0);
    $past = CashShift::open($this->center->id, $this->manager->id, 0, '2026-12-12');

    $invoice = sellInto($past, $this->center->id, $this->item->id, $this->manager->id);

    $movement = $invoice->stockMovements()->where('type', StockMovementType::Sale->value)->first();

    expect($invoice->status)->toBe(InvoiceStatus::Paid)
        ->and($invoice->shift_id)->toBe($past->id)
        ->and($invoice->created_at->toDateString())->toBe('2026-12-12')
        ->and($movement->created_at->toDateString())->toBe('2026-12-12')
        ->and($this->item->fresh()->current_stock)->toBe(18)
        ->and($past->fresh()->computed_cash_income)->toBe(100)
        ->and($today->fresh()->computed_cash_income)->toBe(0);

    // An ordinary sale still goes to today's shift.
    $todaySale = sellInto(null, $this->center->id, $this->item->id, $this->manager->id);

    expect($todaySale->shift_id)->toBe($today->id)
        ->and($todaySale->created_at->toDateString())->toBe('2026-12-16');
});

it('never leaves a backdated sale unpaid, and refuses users without the permission', function () {
    $past = CashShift::open($this->center->id, $this->manager->id, 0, '2026-12-12');

    expect(fn () => sellInto($past, $this->center->id, $this->item->id, $this->manager->id, collect: false))
        ->toThrow(ValidationException::class)
        ->and(fn () => sellInto($past, $this->center->id, $this->item->id, $this->cashier->id))
        ->toThrow(ValidationException::class)
        ->and(Invoice::query()->count())->toBe(0);
});

it('refuses a backdated shift that is closed or belongs to another center', function () {
    $past = CashShift::open($this->center->id, $this->manager->id, 0, '2026-12-12');
    $past->close(0);

    expect(fn () => sellInto($past, $this->center->id, $this->item->id, $this->manager->id))
        ->toThrow(ValidationException::class);

    $other = testCenter();
    $foreign = CashShift::open($other->id, $this->manager->id, 0, '2026-12-12');

    expect(fn () => sellInto($foreign, $this->center->id, $this->item->id, $this->manager->id))
        ->toThrow(ValidationException::class)
        ->and(Invoice::query()->count())->toBe(0);
});

it('closes a backdated shift on its own day', function () {
    $past = CashShift::open($this->center->id, $this->manager->id, 0, '2026-12-12');
    sellInto($past, $this->center->id, $this->item->id, $this->manager->id);

    $past->close(100);

    expect($past->fresh()->closed_at->toDateString())->toBe('2026-12-12')
        ->and($past->fresh()->cash_income)->toBe(100)
        ->and($past->fresh()->difference)->toBe(0);
});

it('does not let today\'s collection fall into a backdated shift', function () {
    CashShift::open($this->center->id, $this->manager->id, 0, '2026-12-12');

    // Only the backdated shift is open: an ordinary collection has no shift.
    expect(fn () => sellInto(null, $this->center->id, $this->item->id, $this->manager->id))
        ->toThrow(ValidationException::class)
        ->and(Invoice::query()->count())->toBe(0);
});

it('lets a manager open a backdated shift from the form, and ignores the box for a cashier', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->actingAs($this->manager);
    Livewire::test(ListCashShifts::class)
        ->callAction('open_shift', ['opening_cash' => 0, 'backdated' => true, 'day' => '2026-12-13'])
        ->assertHasNoActionErrors();

    $past = CashShift::openBackdatedShiftForCenter($this->center->id);
    expect($past?->opened_at->toDateString())->toBe('2026-12-13');

    // Unticked: the ordinary shift for today.
    Livewire::test(ListCashShifts::class)
        ->callAction('open_shift', ['opening_cash' => 0])
        ->assertHasNoActionErrors();
    expect(CashShift::openShiftForCenter($this->center->id)?->opened_at->toDateString())->toBe('2026-12-16');

    // A cashier never sees the box, so a forged value opens nothing backdated.
    $other = testCenter();
    $cashier = User::factory()->create(['role' => Roles::Cashier(), 'city_id' => $other->city_id, 'center_id' => $other->id]);
    $this->actingAs($cashier);
    Livewire::test(ListCashShifts::class)
        ->callAction('open_shift', ['opening_cash' => 0, 'backdated' => true, 'day' => '2026-12-13']);

    expect(CashShift::openBackdatedShiftForCenter($other->id))->toBeNull();
});

it('sells into the backdated shift from the point of sale only after the manager switches to it', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $today = CashShift::open($this->center->id, $this->manager->id, 0);
    $past = CashShift::open($this->center->id, $this->manager->id, 0, '2026-12-12');

    $this->actingAs($this->manager);

    Livewire::test(PointOfSale::class)
        ->set('useBackdatedShift', true)
        ->assertSee('2026-12-12')
        ->assertSet('activeTab', 'all')
        ->set('beneficiaryName', 'زبون')
        ->call('addToCart', 'i-'.$this->item->id)
        ->call('collect')
        ->callMountedAction();

    $invoice = Invoice::query()->sole();
    expect($invoice->shift_id)->toBe($past->id)
        ->and($invoice->created_at->toDateString())->toBe('2026-12-12');

    // Saving unpaid is refused while entering a past day.
    Livewire::test(PointOfSale::class)
        ->set('useBackdatedShift', true)
        ->set('beneficiaryName', 'زبون')
        ->call('addToCart', 'i-'.$this->item->id)
        ->call('saveUnpaid')
        ->assertForbidden();

    // A cashier never sees the switch; forcing it is refused, and nothing
    // reaches the past day.
    $this->actingAs($this->cashier);
    Livewire::test(PointOfSale::class)
        ->assertDontSee(__('pos.shift_switch.today'))
        ->set('useBackdatedShift', true)
        ->set('beneficiaryName', 'زبون')
        ->call('addToCart', 'i-'.$this->item->id)
        ->call('collect')
        ->assertSet('useBackdatedShift', false);

    expect(Invoice::query()->where('shift_id', $past->id)->count())->toBe(1);

    // Without the forced switch the cashier sells into today's shift as usual.
    Livewire::test(PointOfSale::class)
        ->set('beneficiaryName', 'زبون')
        ->call('addToCart', 'i-'.$this->item->id)
        ->call('collect')
        ->callMountedAction();

    expect(Invoice::query()->count())->toBe(2)
        ->and($today->fresh()->computed_cash_income)->toBe(50)
        ->and(Invoice::query()->where('shift_id', $past->id)->count())->toBe(1);
});

it('stops instead of selling into today when the backdated shift was closed meanwhile', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    CashShift::open($this->center->id, $this->manager->id, 0);
    $past = CashShift::open($this->center->id, $this->manager->id, 0, '2026-12-12');

    $this->actingAs($this->manager);

    $pos = Livewire::test(PointOfSale::class)
        ->set('useBackdatedShift', true)
        ->set('beneficiaryName', 'زبون')
        ->call('addToCart', 'i-'.$this->item->id);

    $past->close(0);

    $pos->call('collect')->assertSet('useBackdatedShift', false);

    expect(Invoice::query()->count())->toBe(0);
});
