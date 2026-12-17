<?php

use App\Console\Commands\ApplyInventoryCategories;
use App\Enums\InventoryCategory;
use App\Enums\Roles;
use App\Filament\Resources\InventoryItemResource\Pages\CreateInventoryItem;
use App\Filament\Resources\InventoryItemResource\Pages\EditInventoryItem;
use App\Models\InventoryItem;
use App\Models\User;
use App\Services\FinanceTemplateImporter;
use App\Services\JavaSalesImporter;
use App\Support\JavaSalesSheet;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** An item that still carries a name from before the fixed list (written past the model guard). */
function icOldItem(int $centerId, string $name, ?string $category): InventoryItem
{
    $item = InventoryItem::factory()->create(['center_id' => $centerId, 'name' => $name, 'category' => null]);
    DB::table('inventory_items')->where('id', $item->id)->update(['category' => $category]);

    return $item->refresh();
}

/** A stock template file (header on row 2, items from row 3). */
function icStockFile(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'stock').'.xlsx';
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray([
        'اسم المادة', 'التصنيف', 'الوحدة', 'سعر الشراء', 'سعر البيع', 'الكمية الحالية', 'حد التنبيه', 'المورد', 'تاريخ آخر شراء', 'ملاحظات',
    ], null, 'A2');
    $spreadsheet->getActiveSheet()->fromArray($rows, null, 'A3');
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

/**
 * The reviewed distribution file: one sheet per category, columns
 * id, name, center, state, old category, final category, correction.
 *
 * @param  array<string, list<array{0: int, 1: string, 2?: ?string}>>  $sheets  title => [id, name, correction]
 */
function icDistributionFile(array $sheets): string
{
    $path = tempnam(sys_get_temp_dir(), 'categories').'.xlsx';
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->setTitle('ملخص')->setCellValue('A4', 'التصنيف المقترح');

    foreach ($sheets as $title => $rows) {
        $sheet = $spreadsheet->createSheet()->setTitle($title);
        $sheet->fromArray(['رقم المادة', 'اسم المادة', 'المركز', 'الحالة', 'التصنيف الحالي', 'التصنيف المقترح', 'تصحيحك (إن لزم)', 'ملاحظة'], null, 'A1');

        foreach ($rows as $i => $row) {
            $sheet->fromArray([$row[0], $row[1], 'مركز', 'مفعّلة', 'قديم', $title, $row[2] ?? null], null, 'A'.($i + 2));
        }
    }

    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

function icActAsAdmin(): void
{
    test()->actingAs(User::factory()->create(['role' => Roles::GeneralAdmin()]));
    Filament::setCurrentPanel(Filament::getPanel('admin'));
}

it('refuses a category typed outside the list, whatever writes the item', function () {
    $center = testCenter();

    expect(fn () => InventoryItem::factory()->create(['center_id' => $center->id, 'category' => 'بوفيه']))
        ->toThrow(ValidationException::class);

    expect(InventoryItem::where('category', 'بوفيه')->exists())->toBeFalse();
});

it('stores the exact list name and still allows an item with no category yet', function () {
    $center = testCenter();

    $spaced = InventoryItem::factory()->create(['center_id' => $center->id, 'category' => '  مشروبات   باردة ']);
    $none = InventoryItem::factory()->create(['center_id' => $center->id, 'category' => null]);

    expect($spaced->refresh()->category)->toBe(InventoryCategory::ColdDrinks->value)
        ->and($none->refresh()->category)->toBeNull();
});

it('offers only the list in the item form and requires a choice', function () {
    $center = testCenter();
    icActAsAdmin();

    Livewire::test(CreateInventoryItem::class)
        ->fillForm(['name' => 'شاي', 'center_id' => $center->id, 'unit' => 'piece', 'min_stock_threshold' => 0, 'category' => 'بوفيه'])
        ->call('create')
        ->assertHasFormErrors(['category']);

    Livewire::test(CreateInventoryItem::class)
        ->fillForm(['name' => 'شاي', 'center_id' => $center->id, 'unit' => 'piece', 'min_stock_threshold' => 0, 'category' => null])
        ->call('create')
        ->assertHasFormErrors(['category' => 'required']);

    Livewire::test(CreateInventoryItem::class)
        ->fillForm(['name' => 'شاي', 'center_id' => $center->id, 'unit' => 'piece', 'min_stock_threshold' => 0, 'category' => InventoryCategory::HotDrinks->value])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(InventoryItem::where('name', 'شاي')->value('category'))->toBe(InventoryCategory::HotDrinks->value);
});

it('makes an item with an old category name pick one from the list when edited', function () {
    $center = testCenter();
    $item = icOldItem($center->id, 'اندومي', 'بوفيه');
    icActAsAdmin();

    Livewire::test(EditInventoryItem::class, ['record' => $item->getRouteKey()])
        ->call('save')
        ->assertHasFormErrors(['category']);

    Livewire::test(EditInventoryItem::class, ['record' => $item->getRouteKey()])
        ->fillForm(['category' => InventoryCategory::Food->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($item->refresh()->category)->toBe(InventoryCategory::Food->value);
});

it('rejects a stock file whose category is typed or empty, and saves nothing', function () {
    $center = testCenter();

    $importer = app(FinanceTemplateImporter::class);
    $importer->import(icStockFile([
        ['شاي', 'مشروبات ساخنة', 'قطعة', 20, 40, 0, 0, null, null, null],
        ['بسكويت', 'سناكس', 'قطعة', 20, 40, 0, 0, null, null, null],
        ['قلم', null, 'قطعة', 20, 40, 0, 0, null, null, null],
    ]), $center->id, null);

    expect($importer->errors)->toHaveCount(2)
        ->and($importer->errors[0])->toContain('سناكس')
        ->and($importer->errors[1])->toContain('فارغ')
        ->and(InventoryItem::where('center_id', $center->id)->count())->toBe(0);
});

it('imports a stock file whose categories come from the list', function () {
    $center = testCenter();

    $importer = app(FinanceTemplateImporter::class);
    $importer->import(icStockFile([
        ['شاي', 'مشروبات ساخنة', 'قطعة', 20, 40, 0, 0, null, null, null],
        ['قلم', 'قرطاسية', 'قطعة', 20, 40, 0, 0, null, null, null],
    ]), $center->id, null);

    expect($importer->errors)->toBe([])
        ->and(InventoryItem::where('center_id', $center->id)->orderBy('name')->pluck('category', 'name')->all())
        ->toBe(['شاي' => 'مشروبات ساخنة', 'قلم' => 'قرطاسية']);
});

it('ships the stock template with the category list as a dropdown', function () {
    $sheet = IOFactory::load(base_path('financial_templates/01_المواد_والمستودع.xlsx'))->getSheetByName('المواد');
    $validation = $sheet->getDataValidation('B4');

    expect($sheet->getCell('B2')->getValue())->toBe('التصنيف')
        ->and($validation->getType())->toBe('list')
        ->and($validation->getShowErrorMessage())->toBeTrue()
        ->and($validation->getFormula1())->toBe('"'.implode(',', InventoryCategory::values()).'"');
});

it('places the old POS menu sections on the list when importing old sales', function () {
    $center = testCenter();
    $path = tempnam(sys_get_temp_dir(), 'java-sales').'.xlsx';
    JavaSalesSheet::write($path, [
        [201, '2024-05-10 08:00', 'حلويات', 'كيكتي', 1, 20, 20],
        [201, '2024-05-10 08:00', 'مشروبات بارده', 'بيبسي', 1, 70, 70],
        [201, '2024-05-10 08:00', 'قسم جديد', 'شي ما', 1, 10, 10],
    ], withExample: true);

    app(JavaSalesImporter::class)->import($path, $center->id, null);

    expect(InventoryItem::where('center_id', $center->id)->pluck('category', 'name')->all())->toEqualCanonicalizing([
        'كيكتي' => InventoryCategory::Food->value,
        'بيبسي' => InventoryCategory::ColdDrinks->value,
        'شي ما' => InventoryCategory::Other->value,
    ]);
});

it('maps the names the centers used before the list', function (?string $old, InventoryCategory $expected) {
    expect(InventoryCategory::fromLegacy($old))->toBe($expected);
})->with([
    ['بوفيه', InventoryCategory::Food],
    ['أجنبي', InventoryCategory::Food],
    ['مشروبات بارده', InventoryCategory::ColdDrinks],
    ['ضيافة', InventoryCategory::HotDrinks],
    ['ورقيات', InventoryCategory::Printing],
    ['Others', InventoryCategory::Other],
    ['اشتراك شهري', InventoryCategory::Admissions],
    ['قرطاسية', InventoryCategory::Stationery],
    [null, InventoryCategory::Other],
]);

it('moves items onto the list from the reviewed file only with --apply', function () {
    $center = testCenter();
    $noodles = icOldItem($center->id, 'اندومي', 'بوفيه');
    $pepsi = icOldItem($center->id, 'بيبسي', 'بوفيه');
    $tea = icOldItem($center->id, 'شاي', 'مشروبات ساخنة');
    $stray = icOldItem($center->id, 'مادة جديدة', 'سناكس');

    $file = icDistributionFile([
        'مأكولات' => [[$noodles->id, 'اندومي'], [$pepsi->id, 'بيبسي', 'مشروبات باردة']],
        'مشروبات ساخنة' => [[$tea->id, 'شاي']],
    ]);

    $this->artisan('inventory:apply-categories', ['file' => $file])
        ->expectsOutputToContain('مواد ستُنقل: 2')
        ->expectsOutputToContain('مادة جديدة')
        ->assertSuccessful();

    expect($noodles->refresh()->category)->toBe('بوفيه');

    $this->artisan('inventory:apply-categories', ['file' => $file, '--apply' => true])->assertSuccessful();

    expect($noodles->refresh()->category)->toBe(InventoryCategory::Food->value)
        ->and($pepsi->refresh()->category)->toBe(InventoryCategory::ColdDrinks->value)
        ->and($tea->refresh()->category)->toBe(InventoryCategory::HotDrinks->value)
        ->and($stray->refresh()->category)->toBe('سناكس');
});

it('saves nothing when the file does not match the items', function () {
    $center = testCenter();
    $noodles = icOldItem($center->id, 'اندومي', 'بوفيه');
    $tea = icOldItem($center->id, 'شاي', 'كاسة');

    $file = icDistributionFile([
        'مأكولات' => [[$noodles->id, 'اندومي'], [$tea->id, 'قهوة']],
    ]);

    $this->artisan('inventory:apply-categories', ['file' => $file, '--apply' => true])
        ->expectsOutputToContain('«شاي»')
        ->assertFailed();

    expect($noodles->refresh()->category)->toBe('بوفيه')
        ->and($tea->refresh()->category)->toBe('كاسة');
});

it('saves nothing when a correction is not on the list or an item sits in two categories', function () {
    $center = testCenter();
    $noodles = icOldItem($center->id, 'اندومي', 'بوفيه');
    $tea = icOldItem($center->id, 'شاي', 'كاسة');

    $file = icDistributionFile([
        'مأكولات' => [[$noodles->id, 'اندومي', 'سناكس'], [$tea->id, 'شاي']],
        'مشروبات ساخنة' => [[$tea->id, 'شاي']],
    ]);

    $this->artisan('inventory:apply-categories', ['file' => $file, '--apply' => true])
        ->expectsOutputToContain('«سناكس» غير موجود')
        ->expectsOutputToContain('معاً')
        ->assertFailed();

    expect($noodles->refresh()->category)->toBe('بوفيه')
        ->and($tea->refresh()->category)->toBe('كاسة');
});

it('keeps the reviewed distribution in the project, every item on the list once', function () {
    $command = new ApplyInventoryCategories;
    [$targets, $errors] = (new ReflectionMethod($command, 'readFile'))
        ->invoke($command, database_path(ApplyInventoryCategories::DEFAULT_FILE));

    expect($errors)->toBe([])
        ->and($targets)->toHaveCount(1125);
});

it('reads the reviewed file kept in the project when no file is given', function () {
    $this->artisan('inventory:apply-categories')
        ->expectsOutputToContain(ApplyInventoryCategories::DEFAULT_FILE)
        ->expectsOutputToContain('غير موجودة في قاعدة البيانات')
        ->assertFailed();
});
