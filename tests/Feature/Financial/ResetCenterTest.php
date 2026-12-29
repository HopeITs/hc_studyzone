<?php

use App\Enums\InventoryCategory;
use App\Enums\InvoiceStatus;
use App\Models\CashShift;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\LockedMonth;
use App\Models\Service;
use App\Models\ServiceCategory;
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

describe('--buffet-from', function () {
    beforeEach(function () {
        $category = ServiceCategory::create(['name' => 'Test Category', 'unit' => 'session']);
        $this->service = Service::create(['name' => 'دخولية', 'category_id' => $category->id]);

        $this->tea = InventoryItem::factory()->create(['center_id' => $this->center->id, 'category' => InventoryCategory::HotDrinks->value]);
        $this->paper = InventoryItem::factory()->create(['center_id' => $this->center->id, 'category' => InventoryCategory::Stationery->value]);

        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(12, 0));

        // Only tea: deleted whole.
        $this->teaOnly = Invoice::factory()->create(['center_id' => $this->center->id, 'status' => InvoiceStatus::Paid, 'total' => 30]);
        InvoiceItem::factory()->create(['invoice_id' => $this->teaOnly->id, 'inventory_item_id' => $this->tea->id, 'quantity' => 2, 'unit_price' => 15, 'line_total' => 30]);

        // Admission + tea + paper: keeps admission and paper.
        $this->mixed = Invoice::factory()->create(['center_id' => $this->center->id, 'status' => InvoiceStatus::Paid, 'total' => 135]);
        InvoiceItem::factory()->forService($this->service)->create(['invoice_id' => $this->mixed->id, 'quantity' => 1, 'unit_price' => 100, 'line_total' => 100]);
        InvoiceItem::factory()->create(['invoice_id' => $this->mixed->id, 'inventory_item_id' => $this->tea->id, 'quantity' => 1, 'unit_price' => 15, 'line_total' => 15]);
        InvoiceItem::factory()->create(['invoice_id' => $this->mixed->id, 'inventory_item_id' => $this->paper->id, 'quantity' => 10, 'unit_price' => 2, 'line_total' => 20]);

        // Imported from Java: never touched.
        $this->java = Invoice::factory()->create(['center_id' => $this->center->id, 'status' => InvoiceStatus::Paid, 'total' => 15, 'legacy_key' => 'java:1']);
        InvoiceItem::factory()->create(['invoice_id' => $this->java->id, 'inventory_item_id' => $this->tea->id, 'quantity' => 1, 'unit_price' => 15, 'line_total' => 15]);

        $this->travelTo(now()->setDate(2026, 11, 28)->setTime(12, 0));

        // November: before --buffet-from, kept.
        $this->november = Invoice::factory()->create(['center_id' => $this->center->id, 'status' => InvoiceStatus::Paid, 'total' => 15]);
        InvoiceItem::factory()->create(['invoice_id' => $this->november->id, 'inventory_item_id' => $this->tea->id, 'quantity' => 1, 'unit_price' => 15, 'line_total' => 15]);

        // Another center in December: kept.
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(12, 0));
        $otherTea = InventoryItem::factory()->create(['center_id' => $this->other->id, 'category' => InventoryCategory::HotDrinks->value]);
        $this->otherInvoice = Invoice::factory()->create(['center_id' => $this->other->id, 'status' => InvoiceStatus::Paid, 'total' => 15]);
        InvoiceItem::factory()->create(['invoice_id' => $this->otherInvoice->id, 'inventory_item_id' => $otherTea->id, 'quantity' => 1, 'unit_price' => 15, 'line_total' => 15]);

        $this->travelTo(now()->setDate(2026, 12, 23)->setTime(11, 0));
    });

    it('previews without deleting', function () {
        $this->artisan('finance:reset-center', ['center' => $this->center->id, '--buffet-from' => '2026-12-01'])
            ->expectsOutputToContain('AND other lines')
            ->expectsOutputToContain('[ ] دخولية × 1 = 100')
            ->expectsOutputToContain('[x] '.$this->tea->name.' × 1 = 15')
            ->expectsOutputToContain('only food or drink: deleted whole')
            ->expectsOutputToContain('Preview only')
            ->assertSuccessful();

        expect($this->teaOnly->fresh())->not->toBeNull()
            ->and($this->mixed->items()->count())->toBe(3);
    });

    it('deletes only dashboard food and drink lines since the date', function () {
        $this->artisan('finance:reset-center', ['center' => $this->center->id, '--buffet-from' => '2026-12-01', '--force' => true])
            ->assertSuccessful();

        expect($this->teaOnly->fresh())->toBeNull()
            ->and($this->mixed->fresh()->items()->pluck('line_total')->sort()->values()->all())->toBe([20, 100])
            ->and($this->mixed->fresh()->total)->toBe(120)
            ->and($this->java->fresh()->items()->count())->toBe(1)
            ->and($this->november->fresh()->items()->count())->toBe(1)
            ->and($this->otherInvoice->fresh()->items()->count())->toBe(1)
            ->and($this->invoice->fresh())->not->toBeNull();

        $data = json_decode(File::get(File::files(storage_path('app/center-resets'))[0]->getPathname()), true);
        expect($data['invoice_items_deleted'])->toHaveCount(2)
            ->and($data['invoices_deleted'])->toHaveCount(1);
    });

    it('keeps invoices when the option is not given', function () {
        $this->artisan('finance:reset-center', ['center' => $this->center->id, '--force' => true])->assertSuccessful();

        expect($this->teaOnly->fresh())->not->toBeNull()
            ->and($this->mixed->items()->count())->toBe(3);
    });
});
