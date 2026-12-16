<?php

use App\Enums\InvoiceStatus;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\LockedMonth;
use App\Models\StockMovement;
use App\Services\FinanceTemplateImporter;
use App\Services\JavaSalesExporter;
use App\Services\JavaSalesImporter;
use App\Support\JavaSalesSheet;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Writes an old-system sales Excel file and returns its path. */
function javaSalesFile(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'java-sales').'.xlsx';
    JavaSalesSheet::write($path, $rows, withExample: true);

    return $path;
}

/** Two old invoices (days), new-currency amounts. */
function javaSalesRows(): array
{
    return [
        [101, '2024-05-10 08:00', 'مشروبات ساخنة', 'شاي', 3, 30, 90],
        [101, '2024-05-10 08:00', 'حلويات', 'كيكتي', 2, 20, 40],
        [101, '2024-05-10 08:00', 'مشروبات ساخنة', 'شاي', 1, 0, 0], // hospitality (free)
        [102, '2024-05-11 08:00', 'مشروبات ساخنة', 'شاي', 2, 35, 70],
    ];
}

it('imports each old invoice as a paid invoice with its lines', function () {
    $center = testCenter();
    $importer = app(JavaSalesImporter::class);

    $result = $importer->import(javaSalesFile(javaSalesRows()), $center->id, null);

    expect($importer->errors)->toBe([])
        ->and($result['invoices_created'])->toBe(2)
        ->and($result['lines'])->toBe(4)
        ->and($result['total'])->toBe(200)
        ->and($result['items_created'])->toBe(2);

    $day = Invoice::where('legacy_key', 'java:101')->firstOrFail();
    expect($day->status)->toBe(InvoiceStatus::Paid)
        ->and($day->center_id)->toBe($center->id)
        ->and($day->total)->toBe(130)
        ->and($day->shift_id)->toBeNull()
        ->and($day->created_at->toDateString())->toBe('2024-05-10')
        ->and($day->items)->toHaveCount(3);

    // History only: no stock movements.
    expect(StockMovement::count())->toBe(0);

    // Missing items become inactive placeholders, priced at the last paid price.
    $tea = InventoryItem::where('name', 'شاي')->firstOrFail();
    expect($tea->is_active)->toBeFalse()
        ->and($tea->sale_price)->toBe(35)
        ->and($tea->category)->toBe('مشروبات ساخنة')
        ->and($tea->legacy_key)->toStartWith(JavaSalesImporter::ITEM_KEY_PREFIX);
});

it('links lines to an existing item of the same center by name', function () {
    $center = testCenter();
    $existing = InventoryItem::create(['center_id' => $center->id, 'name' => 'شاي', 'sale_price' => 30, 'is_active' => true]);

    app(JavaSalesImporter::class)->import(javaSalesFile(javaSalesRows()), $center->id, null);

    expect(Invoice::where('legacy_key', 'java:102')->firstOrFail()->items->first()->inventory_item_id)->toBe($existing->id)
        ->and(InventoryItem::where('center_id', $center->id)->count())->toBe(2);
});

it('re-uploading skips unchanged days and replaces a day that grew', function () {
    $center = testCenter();
    $importer = app(JavaSalesImporter::class);
    $importer->import(javaSalesFile(javaSalesRows()), $center->id, null);

    // A newer backup: day 102 has one more line, day 103 is new.
    $rows = javaSalesRows();
    $rows[] = [102, '2024-05-11 08:00', 'حلويات', 'كيكتي', 1, 20, 20];
    $rows[] = [103, '2024-05-12 08:00', 'حلويات', 'كيكتي', 1, 20, 20];

    $result = $importer->import(javaSalesFile($rows), $center->id, null);

    expect($result['invoices_skipped'])->toBe(1)
        ->and($result['invoices_replaced'])->toBe(1)
        ->and($result['invoices_created'])->toBe(1)
        ->and(Invoice::where('center_id', $center->id)->count())->toBe(3)
        ->and(Invoice::where('legacy_key', 'java:102')->firstOrFail()->total)->toBe(90);
});

it('imports into locked months', function () {
    $center = testCenter();
    LockedMonth::create(['year' => 2024, 'month' => 5, 'is_locked' => true, 'locked_at' => now()]);

    $importer = app(JavaSalesImporter::class);
    $importer->import(javaSalesFile(javaSalesRows()), $center->id, null);

    expect($importer->errors)->toBe([])
        ->and(Invoice::where('center_id', $center->id)->count())->toBe(2);
});

it('saves nothing when a row is wrong', function () {
    $center = testCenter();
    $rows = javaSalesRows();
    $rows[] = [104, 'ليس تاريخاً', 'حلويات', 'كيكتي', 1, 20, 20];

    $importer = app(JavaSalesImporter::class);
    $importer->import(javaSalesFile($rows), $center->id, null);

    expect($importer->errors)->toHaveCount(1)
        ->and(Invoice::count())->toBe(0)
        ->and(InventoryItem::count())->toBe(0);
});

it('refuses amounts that look like the old currency', function () {
    $center = testCenter();
    $importer = app(JavaSalesImporter::class);

    $importer->import(javaSalesFile([[1, '2024-05-10', 'مشروبات ساخنة', 'شاي', 1, 3000, 3000]]), $center->id, null);

    expect($importer->errors[0])->toContain('الليرة القديمة')
        ->and(Invoice::count())->toBe(0);
});

it('reports another Excel file as a different template', function () {
    $center = testCenter();
    $path = tempnam(sys_get_temp_dir(), 'other').'.xlsx';
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray(['اسم المادة', 'التصنيف'], null, 'A2');
    (new Xlsx($spreadsheet))->save($path);

    expect(app(JavaSalesImporter::class)->import($path, $center->id, null)['type'])->toBe('other');
});

it('the stock import adopts a placeholder created by the sales import', function () {
    $center = testCenter();
    app(JavaSalesImporter::class)->import(javaSalesFile(javaSalesRows()), $center->id, null);
    $tea = InventoryItem::where('name', 'شاي')->firstOrFail();

    $path = tempnam(sys_get_temp_dir(), 'stock').'.xlsx';
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray([
        'اسم المادة', 'التصنيف', 'الوحدة', 'سعر الشراء', 'سعر البيع', 'الكمية الحالية', 'حد التنبيه', 'المورد', 'تاريخ آخر شراء', 'ملاحظات',
    ], null, 'A2');
    $spreadsheet->getActiveSheet()->fromArray(['شاي', 'مشروبات ساخنة', 'قطعة', 20, 40, 50, 5, null, null, null], null, 'A3');
    (new Xlsx($spreadsheet))->save($path);

    $importer = app(FinanceTemplateImporter::class);
    $importer->import($path, $center->id, null);

    $tea->refresh();
    expect($importer->errors)->toBe([])
        ->and(InventoryItem::where('center_id', $center->id)->where('name', 'شاي')->count())->toBe(1)
        ->and($tea->is_active)->toBeTrue()
        ->and($tea->sale_price)->toBe(40)
        ->and($tea->legacy_key)->toBeNull()
        ->and($tea->current_stock)->toBe(50)
        ->and($tea->invoiceItems()->count())->toBe(3);
});

it('exports Java sales per invoice and item in the new currency, without entry fees', function () {
    config(['database.connections.java_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    $schema = Schema::connection('java_test');

    $schema->create('TBL_Item', function ($table) {
        $table->integer('item_id');
        $table->integer('item_parent_id');
        $table->string('item_name');
    });
    $schema->create('TBL_Mouvment', function ($table) {
        $table->integer('mov_id');
        $table->dateTime('mov_date_open');
    });
    $schema->create('TBL_MouvmentLineHistory', function ($table) {
        $table->integer('lin_mov_header_id');
        $table->integer('lin_item_id');
        $table->dateTime('lin_date');
        $table->float('lin_quantity');
        $table->float('lin_total_amount');
    });

    $db = DB::connection('java_test');
    $db->table('TBL_Item')->insert([
        ['item_id' => 2, 'item_parent_id' => -1, 'item_name' => 'مشروبات ساخنة'],
        ['item_id' => 7, 'item_parent_id' => -1, 'item_name' => 'دخولية'],
        ['item_id' => 17, 'item_parent_id' => 2, 'item_name' => 'شاي'],
        ['item_id' => 67, 'item_parent_id' => 7, 'item_name' => 'يومية'],
    ]);
    $db->table('TBL_Mouvment')->insert(['mov_id' => 9, 'mov_date_open' => '2026-12-09 07:30:00']);
    $db->table('TBL_MouvmentLineHistory')->insert([
        ['lin_mov_header_id' => 9, 'lin_item_id' => 17, 'lin_date' => '2026-12-09 09:00:00', 'lin_quantity' => 1, 'lin_total_amount' => 3000],
        ['lin_mov_header_id' => 9, 'lin_item_id' => 17, 'lin_date' => '2026-12-09 10:00:00', 'lin_quantity' => 2, 'lin_total_amount' => 6000],
        ['lin_mov_header_id' => 9, 'lin_item_id' => 67, 'lin_date' => '2026-12-09 10:00:00', 'lin_quantity' => 1, 'lin_total_amount' => 10000],
    ]);

    $exporter = new JavaSalesExporter;
    $rows = $exporter->rows($db);

    expect($rows)->toBe([[9, '2026-12-09 07:30', 'مشروبات ساخنة', 'شاي', 3, 30.0, 90.0]])
        ->and($exporter->stats['excluded_lines'])->toBe(1)
        ->and($exporter->stats['excluded_total'])->toBe(100.0)
        ->and($exporter->rows($db, excludedSections: []))->toHaveCount(2);
});

/**
 * A raw Java export (one sheet per table): one invoice per day from
 * 2026-06-01, each with a tea line and an entry-fee line. Tea costs 4000 old
 * pounds until the day before $switchDay, then 40 new pounds.
 */
function javaRawWorkbook(int $days, ?string $switchDay = null): string
{
    $spreadsheet = new Spreadsheet;
    $items = $spreadsheet->getActiveSheet()->setTitle('TBL_Item');
    $items->fromArray([
        ['item_id', 'item_name', 'item_parent_id'],
        [2, 'مشروبات ساخنة', -1],
        [7, 'دخولية', -1],
        [17, 'شاي', 2],
        [67, 'يومي', 7],
    ]);

    $invoices = [['mov_id', 'mov_date_open']];
    $lines = [['lin_mov_header_id', 'lin_item_id', 'lin_date', 'lin_quantity', 'lin_total_amount']];

    for ($day = 0; $day < $days; $day++) {
        $date = now()->setDate(2026, 6, 1)->startOfDay()->addDays($day)->setTime(8, 0);
        $serial = Date::PHPToExcel($date);
        $isNew = $switchDay !== null && $date->toDateString() >= $switchDay;

        $invoices[] = [$day + 1, $serial];
        $lines[] = [$day + 1, 17, $serial, 2, $isNew ? 80 : 8000];
        $lines[] = [$day + 1, 67, $serial, 1, $isNew ? 100 : 10000];
    }

    $spreadsheet->createSheet()->setTitle('TBL_Mouvment')->fromArray($invoices);
    $spreadsheet->createSheet()->setTitle('TBL_MouvmentLineHistory')->fromArray($lines);

    $path = tempnam(sys_get_temp_dir(), 'java-raw').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

it('imports the raw Java export directly, leaving out entry fees', function () {
    $center = testCenter();
    $importer = app(JavaSalesImporter::class);

    $result = $importer->import(javaRawWorkbook(3), $center->id, null);

    expect($importer->errors)->toBe([])
        ->and($result['invoices_created'])->toBe(3)
        ->and($result['excluded_lines'])->toBe(3)
        ->and($result['excluded_total'])->toBe(300)
        ->and(Invoice::where('legacy_key', 'java:1')->firstOrFail()->total)->toBe(80)
        ->and(InventoryItem::where('name', 'يومي')->exists())->toBeFalse();
});

it('imports entry fees too when no section is excluded', function () {
    $center = testCenter();

    app(JavaSalesImporter::class)->import(javaRawWorkbook(3), $center->id, null, excludedSections: []);

    expect(Invoice::where('legacy_key', 'java:1')->firstOrFail()->total)->toBe(180);
});

it('refuses a raw export that switched to the new pound when no date is given', function () {
    $center = testCenter();
    $importer = app(JavaSalesImporter::class);

    $importer->import(javaRawWorkbook(30, switchDay: '2026-06-16'), $center->id, null);

    expect($importer->errors)->toHaveCount(1)
        ->and($importer->errors[0])->toContain('2026-06-16')
        ->and(Invoice::count())->toBe(0);
});

it('converts only the amounts before the new pound start date', function () {
    $center = testCenter();
    $importer = app(JavaSalesImporter::class);

    $importer->import(javaRawWorkbook(30, switchDay: '2026-06-16'), $center->id, null, newCurrencyFrom: Carbon::parse('2026-06-16'));

    expect($importer->errors)->toBe([])
        ->and(Invoice::where('legacy_key', 'java:15')->firstOrFail()->total)->toBe(80)  // 2026-06-15: 8000 old
        ->and(Invoice::where('legacy_key', 'java:16')->firstOrFail()->total)->toBe(80); // 2026-06-16: 80 new
});

it('refuses a new pound start date that does not match the file', function () {
    $center = testCenter();
    $importer = app(JavaSalesImporter::class);

    $importer->import(javaRawWorkbook(30), $center->id, null, newCurrencyFrom: Carbon::parse('2026-06-16'));

    expect($importer->errors)->toHaveCount(1)
        ->and(Invoice::count())->toBe(0);
});
