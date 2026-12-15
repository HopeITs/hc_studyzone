<?php

use App\Enums\ExpenseType;
use App\Enums\Roles;
use App\Filament\Resources\ExpenseResource\Pages\EditExpense;
use App\Filament\Resources\InventoryItemResource\Pages\EditInventoryItem;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\ServicePrice;
use App\Models\StudentEducation;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * The live site runs in Asia/Damascus (UTC+3). A date column used to reach
 * the edit form as "2026-12-01T21:00:00Z", which the date picker read as
 * 2026-12-01: every save moved the date one day back.
 */
beforeEach(function () {
    $this->previousTimezone = date_default_timezone_get();
    config(['app.timezone' => 'Asia/Damascus']);
    date_default_timezone_set('Asia/Damascus');

    Filament::setCurrentPanel('admin');
    $this->center = testCenter();
    $this->actingAs(User::factory()->create(['role' => Roles::GeneralAdmin()]));
});

afterEach(function () {
    date_default_timezone_set($this->previousTimezone);
});

it('shows and keeps the last purchase date of a stock item', function () {
    $item = InventoryItem::factory()->create([
        'center_id' => $this->center->id,
        'last_purchase_date' => '2026-12-02',
    ]);

    Livewire::test(EditInventoryItem::class, ['record' => $item->getRouteKey()])
        ->assertSchemaStateSet(['last_purchase_date' => '2026-12-02'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($item->fresh()->last_purchase_date->toDateString())->toBe('2026-12-02');
});

it('shows and keeps the date of an expense', function () {
    $expense = Expense::create([
        'center_id' => $this->center->id,
        'user_id' => auth()->id(),
        'type' => ExpenseType::Operations->value,
        'payee' => 'مورد تجريبي',
        'amount' => 500,
        'date' => today()->toDateString(),
    ]);

    Livewire::test(EditExpense::class, ['record' => $expense->getRouteKey()])
        ->assertSchemaStateSet(['date' => today()->toDateString()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($expense->fresh()->date->toDateString())->toBe(today()->toDateString());
});

it('gives forms the plain calendar date for every date column', function () {
    expect((new InventoryItem(['last_purchase_date' => '2026-12-02']))->toArray()['last_purchase_date'])->toBe('2026-12-02')
        ->and((new Expense(['date' => '2026-12-01']))->toArray()['date'])->toBe('2026-12-01')
        ->and((new ServicePrice(['start_date' => '2026-11-01', 'end_date' => '2026-11-30']))->toArray())
        ->toMatchArray(['start_date' => '2026-11-01', 'end_date' => '2026-11-30'])
        ->and((new StudentEducation(['start_date' => '2025-09-01', 'end_date' => '2026-06-30']))->toArray())
        ->toMatchArray(['start_date' => '2025-09-01', 'end_date' => '2026-06-30']);
});
