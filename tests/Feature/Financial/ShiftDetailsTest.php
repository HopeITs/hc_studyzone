<?php

use App\Enums\EntryType;
use App\Enums\Roles;
use App\Filament\Resources\CashShiftResource\Pages\ListCashShifts;
use App\Filament\Resources\CashShiftResource\Pages\ViewCashShift;
use App\Filament\Resources\EntryResource;
use App\Filament\Resources\ExpenseResource\Pages\ListExpenses;
use App\Filament\Resources\InventoryItemResource\Pages\ListInventoryItems;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Models\CashShift;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\Street;
use App\Models\Student;
use App\Models\StudentEntry;
use App\Models\User;
use App\Services\ShiftDetailsService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 18)->setTime(20, 0));

    $this->center = testCenter();
    $this->manager = User::factory()->create([
        'role' => Roles::CenterAdmin(),
        'city_id' => $this->center->city_id,
        'center_id' => $this->center->id,
    ]);
    $this->shift = CashShift::factory()->create([
        'center_id' => $this->center->id,
        'user_id' => $this->manager->id,
        'opening_cash' => 0,
        'opened_at' => '2026-12-18 09:00:00',
        'closed_at' => null,
        'status' => 'open',
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($this->manager);
});

function sdInvoice($test, int $total, ?int $shiftId, string $name = 'زبون'): Invoice
{
    return Invoice::factory()->paid()->create([
        'center_id' => $test->center->id,
        'user_id' => $test->manager->id,
        'shift_id' => $shiftId,
        'beneficiary_name' => $name,
        'discount' => 0,
        'total' => $total,
    ]);
}

function sdEntry($test, int $fee): StudentEntry
{
    $street = Street::create(['name' => ['en' => 'Test Street'], 'city_id' => $test->center->city_id]);
    $entry = StudentEntry::create([
        'student_id' => Student::factory()->create(['street_id' => $street->id])->id,
        'center_id' => $test->center->id,
        'user_id' => $test->manager->id,
        'entry_type' => EntryType::Daily(),
        'entry_time' => '2026-12-18 10:00:00',
    ]);
    DB::table('student_entries')->where('id', $entry->id)->update(['daily_admission_fee' => $fee]);

    return $entry->fresh();
}

it('matches the financial report when the shift holds the whole day', function () {
    sdInvoice($this, 200, $this->shift->id);
    sdEntry($this, 100);
    Expense::factory()->create(['center_id' => $this->center->id, 'shift_id' => $this->shift->id, 'date' => '2026-12-18', 'amount' => 50]);

    $comparison = app(ShiftDetailsService::class)->comparison($this->shift);

    expect(collect($comparison['lines'])->pluck('shift', 'key')->all())
        ->toBe(['invoices' => 200, 'admissions' => 100, 'expenses' => 50, 'net' => 250])
        ->and(collect($comparison['lines'])->pluck('report', 'key')->all())
        ->toBe(['invoices' => 200, 'admissions' => 100, 'expenses' => 50, 'net' => 250])
        ->and($comparison['rows'])->toBe([]);
});

it('names the records that explain a difference from the report', function () {
    sdInvoice($this, 200, $this->shift->id);
    $loose = sdInvoice($this, 70, null, 'خارج الوردية');

    $comparison = app(ShiftDetailsService::class)->comparison($this->shift);

    expect($comparison['rows'])->toHaveCount(1)
        ->and($comparison['rows'][0]->side)->toBe('report')
        ->and($comparison['rows'][0]->amount)->toBe(70)
        ->and($comparison['rows'][0]->description)->toContain((string) $loose->number)
        ->and($comparison['lines'][3])->toBe(['key' => 'net', 'shift' => 200, 'report' => 270]);
});

it('lists what the shift sold and flags a change after closing', function () {
    $item = InventoryItem::factory()->create(['center_id' => $this->center->id, 'name' => 'شاي أخضر', 'sale_price' => 100]);
    $invoice = sdInvoice($this, 200, $this->shift->id);
    $invoice->items()->create(['inventory_item_id' => $item->id, 'quantity' => 2, 'unit_price' => 100, 'line_total' => 200]);

    expect($invoice->fresh()->itemsSummary())->toBe(['شاي أخضر × 2']);

    Livewire::test(ViewCashShift::class, ['record' => $this->shift->id])
        ->assertOk()
        ->assertSee('شاي أخضر')
        ->assertSee(__('finance.details.matches'));

    $this->shift->close(200);
    $details = app(ShiftDetailsService::class)->details($this->shift);
    expect($details['changed_after_close'])->toBe(0)
        ->and($details['archive']['net'])->toBe(200);

    DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'cancelled']);
    expect(app(ShiftDetailsService::class)->details($this->shift->fresh())['changed_after_close'])->toBe(-200);
});

it('lets every column of the finance lists be hidden', function (string $page) {
    // The general admin sees every column, the center one included.
    $this->actingAs(User::factory()->create(['role' => Roles::GeneralAdmin()]));
    $table = Livewire::test($page)->assertOk()->instance()->getTable();

    foreach ($table->getColumns() as $column) {
        expect($column->isToggleable())->toBeTrue($page.': '.$column->getName());
    }
})->with([ListInvoices::class, ListExpenses::class, ListInventoryItems::class, ListCashShifts::class]);

it('shows what an invoice sold in the invoices list', function () {
    $item = InventoryItem::factory()->create(['center_id' => $this->center->id, 'name' => 'كيك']);
    sdInvoice($this, 60, $this->shift->id)
        ->items()->create(['inventory_item_id' => $item->id, 'quantity' => 3, 'unit_price' => 20, 'line_total' => 60]);

    Livewire::test(ListInvoices::class)->assertSee('كيك × 3');
});

it('offers the heading on receipts and prints at once only from the point of sale', function () {
    $invoice = sdInvoice($this, 60, $this->shift->id);
    $auto = "window.addEventListener('load', () => window.print())";

    $this->get(route('pos.invoice.print', $invoice))->assertOk()
        ->assertSee('receipt-heading-input')->assertDontSee($auto, false);
    $this->get(route('pos.invoice.print', ['invoice' => $invoice, 'auto' => 1]))->assertOk()->assertSee($auto, false);
});

it('prints a visit with its admission fee, for its own center only', function () {
    $entry = sdEntry($this, 125);

    expect(EntryResource::canPrint($entry))->toBeTrue();
    $this->get(route('entries.print', $entry))->assertOk()
        ->assertSee('receipt-heading-input')
        ->assertSee('125')
        ->assertSee($entry->student->getFilamentName());

    $other = testCenter();
    $this->actingAs(User::factory()->create(['role' => Roles::CenterAdmin(), 'city_id' => $other->city_id, 'center_id' => $other->id]));
    $this->get(route('entries.print', $entry))->assertNotFound();
});
