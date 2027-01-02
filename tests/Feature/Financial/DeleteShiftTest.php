<?php

use App\Enums\Roles;
use App\Filament\Resources\CashShiftResource;
use App\Filament\Resources\CashShiftResource\Pages\ListCashShifts;
use App\Filament\Resources\CashShiftResource\Pages\ViewCashShift;
use App\Models\CashShift;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 29)->setTime(10, 0));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->center = testCenter();
    $this->admin = User::factory()->create(['role' => Roles::GeneralAdmin()]);
    $this->manager = User::factory()->create([
        'role' => Roles::CenterAdmin(),
        'city_id' => $this->center->city_id,
        'center_id' => $this->center->id,
    ]);

    // A backdated shift opened by mistake and left empty.
    $this->shift = CashShift::open($this->center->id, $this->admin->id, 25639, '2026-12-23');
});

it('lets the general admin delete an empty open backdated shift and logs it', function () {
    $this->actingAs($this->admin);

    Livewire::test(ListCashShifts::class)
        ->assertTableActionVisible('delete_shift', $this->shift)
        ->callTableAction('delete_shift', $this->shift);

    expect(CashShift::find($this->shift->id))->toBeNull()
        ->and(Activity::query()
            ->where('subject_type', CashShift::class)
            ->where('subject_id', $this->shift->id)
            ->where('event', 'deleted')
            ->exists())->toBeTrue();
});

it('deletes from the shift page and goes back to the list', function () {
    $this->actingAs($this->admin);

    Livewire::test(ViewCashShift::class, ['record' => $this->shift->getRouteKey()])
        ->assertActionVisible('delete_shift')
        ->callAction('delete_shift')
        ->assertRedirect(CashShiftResource::getUrl('index'));

    expect(CashShift::find($this->shift->id))->toBeNull();
});

it('refuses to delete a shift that has an invoice', function () {
    Invoice::factory()->create([
        'center_id' => $this->center->id,
        'user_id' => $this->admin->id,
        'shift_id' => $this->shift->id,
    ]);

    expect(fn () => $this->shift->deleteIfEmpty())->toThrow(ValidationException::class);

    $this->actingAs($this->admin);
    Livewire::test(ListCashShifts::class)
        ->callTableAction('delete_shift', $this->shift)
        ->assertNotified(__('finance.validation.shift_delete_has_invoices', ['count' => 1]));

    expect(CashShift::find($this->shift->id))->not->toBeNull();
});

it('refuses to delete a shift that has an expense', function () {
    Expense::factory()->create([
        'center_id' => $this->center->id,
        'user_id' => $this->admin->id,
        'shift_id' => $this->shift->id,
    ]);

    expect(fn () => $this->shift->deleteIfEmpty())->toThrow(ValidationException::class);

    $this->actingAs($this->admin);
    Livewire::test(ListCashShifts::class)
        ->callTableAction('delete_shift', $this->shift)
        ->assertNotified(__('finance.validation.shift_delete_has_expenses', ['count' => 1]));

    expect(CashShift::find($this->shift->id))->not->toBeNull();
});

it('never deletes a closed shift', function () {
    $this->shift->close(25639);

    expect(fn () => $this->shift->fresh()->deleteIfEmpty())->toThrow(ValidationException::class)
        ->and(CashShift::find($this->shift->id))->not->toBeNull();
});

it('hides the action from a center manager and a city admin, and refuses them on the server', function () {
    $cityAdmin = User::factory()->create(['role' => Roles::CityAdmin(), 'city_id' => $this->center->city_id]);

    foreach ([$this->manager, $cityAdmin] as $user) {
        $this->actingAs($user);

        // The server rule the action re-checks before deleting.
        expect(CashShiftResource::canDelete($this->shift))->toBeFalse();

        // Filament will not run a hidden action, so hidden is enough to test here.
        Livewire::test(ListCashShifts::class)
            ->assertTableActionHidden('delete_shift', $this->shift);

        Livewire::test(ViewCashShift::class, ['record' => $this->shift->getRouteKey()])
            ->assertActionHidden('delete_shift');

        expect(CashShift::find($this->shift->id))->not->toBeNull();
    }
});
