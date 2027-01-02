<?php

use App\Enums\Roles;
use App\Filament\Resources\CashShiftResource\Pages\ViewCashShift;
use App\Models\Invoice;
use App\Models\LockedMonth;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 16)->setTime(10, 30));

    $this->center = testCenter();
    $this->admin = User::factory()->create(['role' => Roles::GeneralAdmin()]);
    $this->manager = User::factory()->create([
        'role' => Roles::CenterAdmin(),
        'city_id' => $this->center->city_id,
        'center_id' => $this->center->id,
    ]);

    // Receipts 2,225; counted typed in the old pound: 991,000 instead of 9,910.
    $this->shift = openShift($this->center);
    Invoice::factory()->paid()->create([
        'center_id' => $this->center->id,
        'shift_id' => $this->shift->id,
        'total' => 2225,
    ]);
    $this->shift->close(991000, 'يوجد خطأ بالوردية');
    $this->shift->refresh();
});

it('corrects the counted cash of a closed shift and recalculates only the difference', function () {
    $this->shift->correctCountedCash(9910, 'انكتب بالعملة القديمة', $this->admin->id);
    $shift = $this->shift->fresh();

    expect($shift->counted_cash)->toBe(9910)
        ->and($shift->difference)->toBe(7685)
        ->and($shift->cash_income)->toBe(2225)
        ->and($shift->original_counted_cash)->toBe(991000)
        ->and($shift->correction_note)->toBe('انكتب بالعملة القديمة')
        ->and($shift->corrected_by)->toBe($this->admin->id)
        ->and($shift->corrected_at)->not->toBeNull()
        ->and($shift->closing_note)->toBe('يوجد خطأ بالوردية')
        ->and($shift->wasCorrected())->toBeTrue();
});

it('keeps the first number typed when a shift is corrected twice', function () {
    $this->shift->correctCountedCash(9900, 'تصحيح أول', $this->admin->id);
    $this->shift->correctCountedCash(9910, 'تصحيح ثاني', $this->admin->id);
    $shift = $this->shift->fresh();

    expect($shift->original_counted_cash)->toBe(991000)
        ->and($shift->counted_cash)->toBe(9910)
        ->and($shift->correction_note)->toBe('تصحيح ثاني');
});

it('refuses a correction without a reason, on an open shift, or in a locked month', function () {
    expect(fn () => $this->shift->correctCountedCash(9910, '   ', $this->admin->id))
        ->toThrow(ValidationException::class)
        ->and($this->shift->fresh()->counted_cash)->toBe(991000);

    $open = openShift(testCenter());
    expect(fn () => $open->correctCountedCash(100, 'سبب', $this->admin->id))
        ->toThrow(ValidationException::class);

    LockedMonth::create(['year' => 2026, 'month' => 12, 'is_locked' => true, 'locked_at' => now()]);
    expect(fn () => $this->shift->correctCountedCash(9910, 'سبب', $this->admin->id))
        ->toThrow(ValidationException::class)
        ->and($this->shift->fresh()->counted_cash)->toBe(991000);
});

it('lets the general admin correct from the shift page', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($this->admin);

    Livewire::test(ViewCashShift::class, ['record' => $this->shift->getRouteKey()])
        ->assertActionVisible('correct_counted_cash')
        ->callAction('correct_counted_cash', [
            'counted_cash' => 9910,
            'correction_note' => 'انكتب بالعملة القديمة',
        ])
        ->assertHasNoActionErrors();

    expect($this->shift->fresh())
        ->counted_cash->toBe(9910)
        ->difference->toBe(7685)
        ->original_counted_cash->toBe(991000);
});

it('requires a reason in the form', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($this->admin);

    Livewire::test(ViewCashShift::class, ['record' => $this->shift->getRouteKey()])
        ->callAction('correct_counted_cash', ['counted_cash' => 9910, 'correction_note' => ''])
        ->assertHasActionErrors(['correction_note' => 'required']);

    expect($this->shift->fresh()->counted_cash)->toBe(991000);
});

it('hides the button from a center manager', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($this->manager);

    Livewire::test(ViewCashShift::class, ['record' => $this->shift->getRouteKey()])
        ->assertActionHidden('correct_counted_cash');

    expect($this->shift->fresh()->counted_cash)->toBe(991000);
});

it('shows the original number and the reason on the close report', function () {
    $this->shift->correctCountedCash(9910, 'انكتب بالعملة القديمة', $this->admin->id);
    $this->actingAs($this->admin);

    $this->get(route('cash-shifts.print', $this->shift))
        ->assertOk()
        ->assertSee('9,910')
        ->assertSee('991,000')
        ->assertSee('انكتب بالعملة القديمة');
});
