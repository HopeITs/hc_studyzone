<?php

use App\Enums\InvoiceStatus;
use App\Models\CashShift;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\LockedMonth;
use App\Models\StockMovement;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 23)->setTime(11, 0));

    $this->center = testCenter();
    $this->other = testCenter();

    $this->item = InventoryItem::factory()->create(['center_id' => $this->center->id]);
    StockMovement::factory()->create(['center_id' => $this->center->id, 'inventory_item_id' => $this->item->id, 'quantity' => 40]);
    StockMovement::factory()->create(['center_id' => $this->center->id, 'inventory_item_id' => $this->item->id, 'quantity' => -7]);

    $this->shift = CashShift::factory()->create(['center_id' => $this->center->id, 'opened_at' => '2026-12-01 09:00:00']);
    $this->invoice = Invoice::factory()->create(['center_id' => $this->center->id, 'shift_id' => $this->shift->id, 'status' => InvoiceStatus::Paid]);
    $this->expense = Expense::factory()->create(['center_id' => $this->center->id, 'shift_id' => $this->shift->id, 'date' => '2026-12-05']);

    $this->otherItem = InventoryItem::factory()->create(['center_id' => $this->other->id]);
    StockMovement::factory()->create(['center_id' => $this->other->id, 'inventory_item_id' => $this->otherItem->id, 'quantity' => 12]);
    $this->otherShift = CashShift::factory()->create(['center_id' => $this->other->id]);
});

afterEach(function () {
    File::deleteDirectory(storage_path('app/center-resets'));
});

it('only previews without --force', function () {
    $this->artisan('finance:reset-center', ['center' => $this->center->id])
        ->expectsOutputToContain('Preview only')
        ->assertSuccessful();

    expect(CashShift::where('center_id', $this->center->id)->count())->toBe(1)
        ->and($this->item->fresh()->current_stock)->toBe(33);
});

it('deletes the center shifts and stock but keeps invoices, expenses and items', function () {
    $this->artisan('finance:reset-center', ['center' => $this->center->id, '--force' => true])
        ->expectsOutputToContain('Backup:')
        ->assertSuccessful();

    expect(CashShift::where('center_id', $this->center->id)->count())->toBe(0)
        ->and(StockMovement::where('center_id', $this->center->id)->count())->toBe(0)
        ->and($this->item->fresh())->not->toBeNull()
        ->and($this->item->fresh()->current_stock)->toBe(0)
        ->and($this->invoice->fresh()->shift_id)->toBeNull()
        ->and($this->invoice->fresh()->status)->toBe(InvoiceStatus::Paid)
        ->and($this->expense->fresh()->shift_id)->toBeNull();

    $backup = File::files(storage_path('app/center-resets'));
    expect($backup)->toHaveCount(1);
    $data = json_decode(File::get($backup[0]->getPathname()), true);
    expect($data['cash_shifts'])->toHaveCount(1)
        ->and($data['stock_movements'])->toHaveCount(2);
});

it('leaves other centers alone', function () {
    $this->artisan('finance:reset-center', ['center' => $this->center->id, '--force' => true])->assertSuccessful();

    expect($this->otherShift->fresh())->not->toBeNull()
        ->and($this->otherItem->fresh()->current_stock)->toBe(12);
});

it('lets a new count set the opening stock after the reset', function () {
    $this->artisan('finance:reset-center', ['center' => $this->center->id, '--force' => true])->assertSuccessful();

    $this->item->fresh()->recordCountAdjustment(15, 'رصيد افتتاح — جرد 23/12', null);

    expect($this->item->fresh()->current_stock)->toBe(15);
});

it('refuses when a row is in a locked month', function () {
    LockedMonth::create(['year' => 2026, 'month' => 12, 'is_locked' => true, 'locked_at' => now()]);

    $this->artisan('finance:reset-center', ['center' => $this->center->id, '--force' => true])
        ->expectsOutputToContain('locked month')
        ->assertFailed();

    expect(CashShift::where('center_id', $this->center->id)->count())->toBe(1);
});
