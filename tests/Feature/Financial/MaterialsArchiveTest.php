<?php

use App\Enums\EntryType;
use App\Enums\ExpenseType;
use App\Enums\InvoiceStatus;
use App\Enums\Roles;
use App\Filament\Pages\FinancialReport;
use App\Models\Center;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Street;
use App\Models\Student;
use App\Models\StudentEntry;
use App\Models\User;
use App\Services\FinanceReportService;
use App\Support\MonthlySubscription;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->center = testCenter();
    $this->admin = User::factory()->create(['role' => Roles::GeneralAdmin()]);
    $street = Street::create(['name' => ['en' => 'Test Street'], 'city_id' => $this->center->city_id]);
    $this->student = Student::factory()->create(['street_id' => $street->id]);
    $this->today = today()->toDateString();
});

function maInvoice(Center $center, int $total, array $attrs = []): Invoice
{
    return Invoice::factory()->create(array_merge([
        'center_id' => $center->id,
        'status' => InvoiceStatus::Paid,
        'beneficiary_name' => 'طالب سري',
        'total' => $total,
    ], $attrs));
}

function maItem(Center $center, string $name, ?string $category, string $unit = 'piece'): InventoryItem
{
    $item = InventoryItem::factory()->create([
        'center_id' => $center->id,
        'name' => $name,
        'category' => null,
        'unit' => $unit,
    ]);

    // Old category names stay readable in the archive even though the model
    // now only accepts the fixed list, so they are written to the table.
    DB::table('inventory_items')->where('id', $item->id)->update(['category' => $category]);

    return $item->refresh();
}

function maLine(Invoice $invoice, InventoryItem $item, int $quantity, int $price): InvoiceItem
{
    return InvoiceItem::create([
        'invoice_id' => $invoice->id,
        'inventory_item_id' => $item->id,
        'service_id' => null,
        'quantity' => $quantity,
        'unit_price' => $price,
        'line_total' => $quantity * $price,
    ]);
}

function maEntry($test, EntryType $type, array $fees = [], ?Center $center = null): StudentEntry
{
    $entry = StudentEntry::create([
        'student_id' => $test->student->id,
        'center_id' => ($center ?? $test->center)->id,
        'user_id' => $test->admin->id,
        'entry_type' => $type(),
        'entry_time' => $test->today.' 10:00:00',
        // Free entries give a reason.
        'discount_note' => $type === EntryType::Free ? 'test' : null,
    ]);

    // Fees are snapshotted by the app; set them outright so the test is exact.
    DB::table('student_entries')->where('id', $entry->id)->update(array_merge([
        'daily_admission_fee' => null,
        'monthly_admission_fee' => null,
        'monthly_status' => null,
    ], $fees));

    return $entry;
}

/** @return array<string, object> row name => row, across all groups */
function maRows(array $archive): array
{
    $rows = [];

    foreach ($archive['groups'] as $group) {
        foreach ($group['rows'] as $row) {
            $rows[$row->name] = (object) ((array) $row + ['group' => $group['name']]);
        }
    }

    return $rows;
}

it('groups sold items into the point-of-sale tabs with quantities, like the Java report', function () {
    $threeInOne = maItem($this->center, '3in1', 'مشروبات ساخنة');
    $pepsi = maItem($this->center, 'ببسي', 'مشروبات باردة');
    $indomie = maItem($this->center, 'اندومي', 'مأكولات');
    $pen = maItem($this->center, 'قلم حبر', 'قرطاسية');
    $mystery = maItem($this->center, 'شي غريب', null);

    $first = maInvoice($this->center, 35000 + 20000 + 5000);
    maLine($first, $threeInOne, 7, 5000);
    maLine($first, $indomie, 4, 5000);
    maLine($first, $pen, 1, 5000);

    $second = maInvoice($this->center, 15000 + 10000 + 1000);
    maLine($second, $threeInOne, 3, 5000);
    maLine($second, $pepsi, 1, 10000);
    maLine($second, $mystery, 1, 1000);

    $archive = app(FinanceReportService::class)->materialsArchive(['from' => $this->today, 'to' => $this->today]);
    $rows = maRows($archive);

    // The same item on two invoices is one row.
    expect($rows['3in1']->quantity)->toBe(10)
        ->and($rows['3in1']->total)->toBe(50000)
        ->and($rows['3in1']->price)->toBe(5000)
        ->and($rows['3in1']->unit)->toBe(__('inventory.units.piece'))
        ->and($rows['3in1']->group)->toBe('مشروبات')
        ->and($rows['ببسي']->group)->toBe('مشروبات')
        ->and($rows['اندومي']->group)->toBe('مأكولات')
        ->and($rows['قلم حبر']->group)->toBe('قرطاسية')
        ->and($rows['شي غريب']->group)->toBe('أخرى');

    // Fixed tabs in POS order, «أخرى» last.
    expect(array_column($archive['groups'], 'name'))->toBe(['قرطاسية', 'مشروبات', 'مأكولات', 'أخرى']);

    expect($archive['drinks'])->toBe(60000)
        ->and($archive['food'])->toBe(20000)
        ->and($archive['other'])->toBe(6000)
        ->and($archive['gross'])->toBe(86000)
        ->and($archive['net'])->toBe(86000);
});

it('counts the buffet categories the centers use as food and drinks', function () {
    $invoice = maInvoice($this->center, 5000 + 3000 + 2000);
    maLine($invoice, maItem($this->center, '3in1', 'كاسة'), 1, 5000);
    maLine($invoice, maItem($this->center, 'اندومي', 'بوفيه'), 1, 3000);
    maLine($invoice, maItem($this->center, 'تويكس', 'أجنبي'), 1, 2000);

    $archive = app(FinanceReportService::class)->materialsArchive(['from' => $this->today, 'to' => $this->today]);

    expect(array_column($archive['groups'], 'name'))->toBe(['مشروبات', 'مأكولات'])
        ->and($archive['drinks'])->toBe(5000)
        ->and($archive['food'])->toBe(5000)
        ->and($archive['other'])->toBe(0);
});

it('leaves out unpaid invoices, other days and centers outside the filter', function () {
    $tea = maItem($this->center, 'شاي', 'مشروبات ساخنة');
    $other = testCenter();
    $otherTea = maItem($other, 'شاي', 'مشروبات ساخنة');

    maLine(maInvoice($this->center, 3000), $tea, 1, 3000);
    maLine(maInvoice($this->center, 3000, ['status' => InvoiceStatus::Unpaid]), $tea, 1, 3000);
    maLine(maInvoice($this->center, 3000, ['created_at' => today()->subDay()]), $tea, 1, 3000);
    maLine(maInvoice($other, 3000), $otherTea, 1, 3000);

    $archive = app(FinanceReportService::class)->materialsArchive([
        'from' => $this->today,
        'to' => $this->today,
        'center_ids' => [$this->center->id],
    ]);

    expect(maRows($archive)['شاي']->quantity)->toBe(1)
        ->and($archive['gross'])->toBe(3000);

    // Without a center filter both centers' tea merge into one row.
    $all = app(FinanceReportService::class)->materialsArchive(['from' => $this->today, 'to' => $this->today]);

    expect(maRows($all)['شاي']->quantity)->toBe(2);
});

it('counts entries per type first, with free entries and the fees that were income', function () {
    $dailyA = maEntry($this, EntryType::Daily);
    $dailyB = maEntry($this, EntryType::Daily);
    $charged = maEntry($this, EntryType::Monthly);
    $covered = maEntry($this, EntryType::Monthly);
    maEntry($this, EntryType::Free);
    maEntry($this, EntryType::Free);
    maEntry($this, EntryType::Free);

    // Set the fees only now: every new monthly visit makes the app recompute
    // the student's earlier monthly visits.
    DB::table('student_entries')->whereIn('id', [$dailyA->id, $dailyB->id])->update(['daily_admission_fee' => 10000]);
    DB::table('student_entries')->where('id', $charged->id)
        ->update(['monthly_admission_fee' => 150000, 'monthly_status' => MonthlySubscription::CHARGED]);
    DB::table('student_entries')->where('id', $covered->id)
        ->update(['monthly_admission_fee' => null, 'monthly_status' => 'covered']);

    $tea = maItem($this->center, 'شاي', 'مشروبات ساخنة');
    maLine(maInvoice($this->center, 3000), $tea, 1, 3000);

    $filters = ['from' => $this->today, 'to' => $this->today];
    $archive = app(FinanceReportService::class)->materialsArchive($filters);
    $rows = maRows($archive);

    expect($archive['groups'][0]['name'])->toBe('دخوليات')
        ->and($archive['entries'])->toBe(['count' => 7, 'total' => 170000, 'free' => 3])
        ->and($rows[__('general.entry-types.'.EntryType::Daily())]->quantity)->toBe(2)
        ->and($rows[__('general.entry-types.'.EntryType::Daily())]->price)->toBe(10000)
        ->and($rows[__('general.entry-types.'.EntryType::Monthly())]->quantity)->toBe(2)
        ->and($rows[__('general.entry-types.'.EntryType::Monthly())]->total)->toBe(150000)
        ->and($rows[__('general.entry-types.'.EntryType::Free())]->quantity)->toBe(3)
        ->and($rows[__('general.entry-types.'.EntryType::Free())]->total)->toBe(0)
        ->and($archive['other'])->toBe(170000);

    // The archive adds up to the same income as the totals cards.
    expect($archive['net'])->toBe(app(FinanceReportService::class)->unifiedTotals($filters)['income']);
});

it('reports discounts apart and gives invoices without lines their own row so it still adds up', function () {
    $tea = maItem($this->center, 'شاي', 'مشروبات ساخنة');
    maLine(maInvoice($this->center, 9000 - 1000, ['discount' => 1000]), $tea, 3, 3000);

    // An imported invoice: a total, no lines.
    maInvoice($this->center, 25000);

    $filters = ['from' => $this->today, 'to' => $this->today];
    $archive = app(FinanceReportService::class)->materialsArchive($filters);
    $unitemized = maRows($archive)[__('reports.archive.unitemized')];

    expect($unitemized->total)->toBe(25000)
        ->and($unitemized->quantity)->toBe(1)
        ->and($unitemized->group)->toBe('أخرى')
        ->and($archive['gross'])->toBe(34000)
        ->and($archive['discounts'])->toBe(1000)
        ->and($archive['net'])->toBe(33000)
        ->and($archive['net'])->toBe(app(FinanceReportService::class)->unifiedTotals($filters)['income']);
});

it('shows the archive on the financial report page without any student or customer name', function () {
    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $tea = maItem($this->center, 'شاي أخضر', 'مشروبات ساخنة');
    maLine(maInvoice($this->center, 3000, ['beneficiary_name' => 'جورج يوسف حداد']), $tea, 1, 3000);
    maEntry($this, EntryType::Free);
    Expense::factory()->create([
        'center_id' => $this->center->id,
        'type' => ExpenseType::Operations,
        'amount' => 2000,
        'date' => $this->today,
        'payee' => 'مورد الشاي',
    ]);

    Livewire::test(FinancialReport::class)
        ->assertOk()
        ->assertSee(__('reports.archive.title'))
        ->assertSee('شاي أخضر')
        ->assertSee(__('reports.cards.free_entries'))
        ->assertSee('مورد الشاي')
        ->assertDontSee('جورج يوسف حداد');
});

it('prints the daily summary receipt for the chosen day without names', function () {
    $this->actingAs($this->admin);

    $tea = maItem($this->center, 'كمون ليمون', 'مشروبات ساخنة');
    maLine(maInvoice($this->center, 6000, ['beneficiary_name' => 'جورج يوسف حداد']), $tea, 2, 3000);

    $this->get(route('finance.daily-summary', ['from' => $this->today, 'to' => $this->today]))
        ->assertOk()
        ->assertSee(__('reports.summary.title'))
        ->assertSee('كمون ليمون')
        ->assertSee(__('reports.summary.grand_total'))
        ->assertDontSee('جورج يوسف حداد');
});

it('keeps a city admin\'s daily summary inside their own city', function () {
    $own = maItem($this->center, 'متة', 'مشروبات ساخنة');
    $foreignCenter = testCenter();
    $foreign = maItem($foreignCenter, 'زهورات', 'مشروبات ساخنة');

    maLine(maInvoice($this->center, 6000), $own, 1, 6000);
    maLine(maInvoice($foreignCenter, 3000), $foreign, 1, 3000);

    $cityAdmin = User::factory()->create(['role' => Roles::CityAdmin(), 'city_id' => $this->center->city_id]);

    $this->actingAs($cityAdmin)
        ->get(route('finance.daily-summary', [
            'from' => $this->today,
            'to' => $this->today,
            'center_ids' => [$foreignCenter->id],
        ]))
        ->assertOk()
        ->assertSee('متة')
        ->assertDontSee('زهورات');
});

it('refuses the daily summary to roles without finance access', function () {
    $center = testCenter();
    $cashier = User::factory()->create([
        'role' => Roles::Cashier(),
        'city_id' => $center->city_id,
        'center_id' => $center->id,
    ]);

    $this->actingAs($cashier)
        ->get(route('finance.daily-summary'))
        ->assertForbidden();
});
