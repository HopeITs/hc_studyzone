<?php

use App\Enums\EntryType;
use App\Enums\InvoiceStatus;
use App\Enums\Roles;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Models\Center;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\Street;
use App\Models\Student;
use App\Models\StudentEntry;
use App\Models\User;
use App\Services\JavaSalesExporter;
use App\Services\JavaSalesImporter;
use App\Support\JavaSaleLine;
use App\Support\JavaSalesSheet;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** A converted old-sales file where «دخوليات» holds both entry fees and services. */
function mixedSectionFile(): string
{
    $path = tempnam(sys_get_temp_dir(), 'java-mixed').'.xlsx';
    JavaSalesSheet::write($path, [
        [301, '2024-05-10 08:00', 'مشروبات ساخنة', 'شاي', 3, 30, 90],
        [301, '2024-05-10 08:00', 'دخوليات', 'يومي', 4, 100, 400],
        [301, '2024-05-10 08:00', 'دخوليات', 'خدمة انترنت', 2, 50, 100],
        [302, '2024-05-11 08:00', 'دخوليات', 'يومي', 1, 100, 100],
        [302, '2024-05-11 08:00', 'دخوليات', 'خدمة انترنت', 1, 50, 50],
    ]);

    return $path;
}

it('knows entry fees from services, whatever the section is called', function (string $section, string $name, bool $excluded) {
    expect(JavaSaleLine::isExcluded($section, $name, JavaSalesExporter::ENTRY_SECTIONS))->toBe($excluded);
})->with([
    ['دخولية', 'يومية', true],
    ['دخوليات', 'يومي', true],
    ['دخوليات', 'دخولية Loyalty Cards', true],
    ['دخوليات', 'دخولية بطاقات كنيسة', true],
    ['دخوليات', 'طالب قاعة', true],
    ['دخوليات', 'مشترك شهري', true],
    ['Entries', 'شي غير معروف', true],
    ['بسكويت', 'دخولية بطاقة كنيسة', true],   // filed under the wrong section
    ['دخوليات', 'خدمة انترنت', false],
    ['دخوليات', 'خدمة طباعة', false],
    ['دخوليات', 'ساعتين مرسم', false],
    ['دخوليات', 'ساعة مكرتور', false],
    ['دخوليات', 'خدمة حجز قاعة', false],
    ['Entries', 'اشتراك شهري 2000 ل.س ج', false],   // a paid subscription (Armenian)
    ['اشتراك شهري', 'اشتراك شهري', false],
    ['مشروبات ساخنة', 'شاي', false],
    ['حلويات', 'معكرونة', false],
]);

it('leaves out only the section typed when it is not the entry section', function () {
    expect(JavaSaleLine::isExcluded('حلويات', 'كيكتي', ['حلويات']))->toBeTrue()
        ->and(JavaSaleLine::isExcluded('دخوليات', 'يومي', ['حلويات']))->toBeFalse()
        ->and(JavaSaleLine::isExcluded(null, 'يومي', []))->toBeFalse();
});

it('imports the services of the entry section without its entry fees', function () {
    $center = testCenter();
    $importer = app(JavaSalesImporter::class);

    $result = $importer->import(mixedSectionFile(), $center->id, null);

    expect($importer->errors)->toBe([])
        ->and($result['excluded_lines'])->toBe(2)
        ->and($result['excluded_total'])->toBe(500)
        ->and(Invoice::where('legacy_key', 'java:301')->firstOrFail()->total)->toBe(190)
        ->and(Invoice::where('legacy_key', 'java:302')->firstOrFail()->total)->toBe(50);
});

it('previews what goes in and what is left out, and saves nothing', function () {
    $center = testCenter();
    $importer = app(JavaSalesImporter::class);

    $preview = $importer->preview(mixedSectionFile(), $center->id);

    expect($importer->errors)->toBe([])
        ->and($preview['imported_total'])->toBe(240)
        ->and($preview['excluded_total'])->toBe(500)
        ->and($preview['excluded'][0])->toMatchArray(['section' => 'دخوليات', 'quantity' => 5, 'names' => ['يومي']])
        // No entries on the dashboard: these fees would be in no report.
        ->and($preview['missing_entry_days'])->toBe(2)
        ->and($preview['missing_entry_total'])->toBe(500)
        ->and(Invoice::count())->toBe(0);
});

/** Internet paid on the dashboard on 2024-05-10 (and a cancelled one on 05-11), plus one daily entry. */
function dashboardInternetDay(Center $center): void
{
    $category = ServiceCategory::create(['name' => 'خدمات', 'unit' => 'day']);
    $internet = Service::create([
        'name' => 'انترنت', 'category_id' => $category->id, 'reference_column_name' => 'use_internet', 'is_active' => true,
    ]);

    // Paid on 05-10 in this center; 05-11 was cancelled, so it does not count.
    foreach (['2024-05-10' => InvoiceStatus::Paid, '2024-05-11' => InvoiceStatus::Cancelled] as $day => $status) {
        Invoice::withoutLockedMonthGuard(fn () => InvoiceItem::withoutLockedMonthGuard(function () use ($center, $internet, $day, $status) {
            $invoice = Invoice::create([
                'center_id' => $center->id, 'number' => Invoice::nextNumberFor($center->id), 'status' => $status, 'beneficiary_name' => 'طالب',
                'discount' => 0, 'total' => 50, 'created_at' => $day.' 12:00:00', 'updated_at' => $day.' 12:00:00',
            ]);
            InvoiceItem::query()->insert([
                'invoice_id' => $invoice->id, 'service_id' => $internet->id, 'quantity' => 1, 'unit_price' => 50, 'line_total' => 50,
            ]);
        }));
    }

    $student = Student::factory()->create([
        'street_id' => Street::create(['name' => ['en' => 'Test Street'], 'city_id' => $center->city_id])->id,
    ]);
    $entry = StudentEntry::create([
        'student_id' => $student->id, 'center_id' => $center->id, 'user_id' => User::factory()->create()->id,
        'entry_type' => EntryType::Daily->value, 'entry_time' => '2024-05-10 09:00:00',
    ]);
    StudentEntry::query()->whereKey($entry->id)->update(['daily_admission_fee' => 100]);
}

it('tells blank paper and cardboard from prints and other goods', function (string $name, ?string $kind) {
    expect(JavaSaleLine::serviceReference($name))->toBe($kind);
})->with([
    ['ورق A4 ابيض 2 ل.س.ج', 'paper_a4'],
    ['ورق ابيض A4', 'paper_a4'],
    ['ورق A5ابيض 1 لٍ.س.ج', 'paper_a5'],
    ['ورق ابيض', 'paper'],
    ['ورق', 'paper'],
    ['كرتون كونسون A0 ابيض 100 ل.س.ج', 'cardboard_a0'],
    ['كرتون A3', 'cardboard_a3'],
    ['A4', 'paper_a4'],
    ["\u{0650}A4", 'paper_a4'],   // a stray vowel mark, as one center typed it
    ['A4 1 ل.س ج', 'paper_a4'],
    ['كرتون (صور) A0 ابيض 200 ل.س.ج', 'use_printer'],
    ['رول متر (كتابة) ابيض 150 ل.س.ج', 'use_printer'],
    ['مسند ورق 150 ل.س.ج', null],
    ['ورق ميليمتري 10 ل.س.ج', null],
    ['ورقة زبدة', null],
    ['دفتر 180 ورقة كبير 200 ل.س ج', null],
    ['ممحاة كرتون 30 ل.س.ج', null],
    ['رول بركات 30 ل.س.ج', null],
]);

it('leaves to the dashboard the paper and cardboard it already sold that day', function () {
    $center = testCenter();
    $category = ServiceCategory::create(['name' => 'خدمة ورقية', 'unit' => 'paper']);

    Invoice::withoutLockedMonthGuard(fn () => InvoiceItem::withoutLockedMonthGuard(function () use ($center, $category) {
        $invoice = Invoice::create([
            'center_id' => $center->id, 'number' => Invoice::nextNumberFor($center->id), 'status' => InvoiceStatus::Paid, 'beneficiary_name' => 'طالب',
            'discount' => 0, 'total' => 110, 'created_at' => '2024-05-10 12:00:00', 'updated_at' => '2024-05-10 12:00:00',
        ]);

        foreach (['ورق ابيض A4' => 10, 'كرتون كونسون A0' => 100] as $name => $price) {
            $service = Service::create(['name' => $name, 'category_id' => $category->id, 'reference_column_name' => 'stationary', 'is_active' => true]);
            InvoiceItem::query()->insert([
                'invoice_id' => $invoice->id, 'service_id' => $service->id, 'quantity' => 1, 'unit_price' => $price, 'line_total' => $price,
            ]);
        }
    }));

    $path = tempnam(sys_get_temp_dir(), 'java-paper').'.xlsx';
    JavaSalesSheet::write($path, [
        [501, '2024-05-10 08:00', 'قرطاسية', 'ورق A4 ابيض 2 ل.س.ج', 5, 2, 10],
        [501, '2024-05-10 08:00', 'قرطاسية', 'كرتون كونسون A0 ابيض 100 ل.س.ج', 1, 100, 100],
        [501, '2024-05-10 08:00', 'طباعة', 'A4', 3, 1, 3],
        // Not sold on the dashboard that day: another size, and other stationery.
        [501, '2024-05-10 08:00', 'قرطاسية', 'كرتون A1 ابيض 100 ل.س.ج', 2, 100, 200],
        [501, '2024-05-10 08:00', 'قرطاسية', 'قلم حبر', 1, 50, 50],
        // A day the dashboard sold no paper.
        [502, '2024-05-11 08:00', 'قرطاسية', 'ورق A4 ابيض 2 ل.س.ج', 7, 2, 14],
    ]);

    $preview = app(JavaSalesImporter::class)->preview($path, $center->id);

    expect($preview['on_dashboard_total'])->toBe(113)
        ->and($preview['imported_total'])->toBe(264);

    $importer = app(JavaSalesImporter::class);
    $result = $importer->import($path, $center->id, null);

    expect($importer->errors)->toBe([])
        ->and($result['dashboard_lines'])->toBe(3)
        ->and(Invoice::where('legacy_key', 'java:501')->firstOrFail()->total)->toBe(250)
        ->and(Invoice::where('legacy_key', 'java:502')->firstOrFail()->total)->toBe(14);
});

it('leaves to the dashboard the services it already sold that day', function () {
    $center = testCenter();
    dashboardInternetDay($center);

    $preview = app(JavaSalesImporter::class)->preview(mixedSectionFile(), $center->id);

    expect($preview['on_dashboard_total'])->toBe(100)
        ->and($preview['on_dashboard'][0])->toMatchArray(['section' => 'دخوليات', 'names' => ['خدمة انترنت']])
        // 05-11 was cancelled on the dashboard: Java keeps that day's internet.
        ->and($preview['imported_total'])->toBe(140)
        ->and($preview['missing_entry_days'])->toBe(1)
        ->and($preview['missing_entry_total'])->toBe(100)
        // Another center's sales are not compared.
        ->and(app(JavaSalesImporter::class)->preview(mixedSectionFile(), testCenter()->id)['on_dashboard'])->toBe([]);

    $importer = app(JavaSalesImporter::class);
    $result = $importer->import(mixedSectionFile(), $center->id, null);

    expect($importer->errors)->toBe([])
        ->and($result['dashboard_lines'])->toBe(1)
        ->and($result['dashboard_total'])->toBe(100)
        ->and(Invoice::where('legacy_key', 'java:301')->firstOrFail()->total)->toBe(90)
        ->and(Invoice::where('legacy_key', 'java:302')->firstOrFail()->total)->toBe(50);
});

it('imports monthly subscriptions only until the dashboard began registering them', function () {
    $center = testCenter();
    $path = tempnam(sys_get_temp_dir(), 'java-monthly').'.xlsx';
    JavaSalesSheet::write($path, [
        [401, '2024-05-08 08:00', 'Entries', 'اشتراك شهري', 1, 900, 900],
        [402, '2024-05-12 08:00', 'Entries', 'اشتراك شهري', 1, 900, 900],
        [402, '2024-05-12 08:00', 'Entries', 'يومي', 2, 50, 100],
    ]);
    // The dashboard's first subscription: 05-10, another day than Java's.
    DB::table('student_subscriptions')->insert([
        'student_id' => Student::factory()->create([
            'street_id' => Street::create(['name' => ['en' => 'Test Street'], 'city_id' => $center->city_id])->id,
        ])->id,
        'center_id' => $center->id, 'starts_on' => '2024-05-10', 'ends_on' => '2024-06-09', 'amount' => 900,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $preview = app(JavaSalesImporter::class)->preview($path, $center->id);

    expect($preview['imported_total'])->toBe(900)
        ->and($preview['on_dashboard_total'])->toBe(900)
        ->and($preview['excluded_total'])->toBe(100);

    $result = app(JavaSalesImporter::class)->import($path, $center->id, null);

    expect($result['dashboard_lines'])->toBe(1)
        ->and(Invoice::where('legacy_key', 'java:401')->firstOrFail()->total)->toBe(900)
        ->and(Invoice::where('legacy_key', 'java:402')->exists())->toBeFalse();

    // A later file that begins after that first subscription.
    JavaSalesSheet::write($path, [[403, '2024-05-20 08:00', 'Entries', 'اشتراك شهري', 1, 900, 900]]);

    expect(app(JavaSalesImporter::class)->preview($path, $center->id)['on_dashboard_total'])->toBe(900);
});

it('shows the review step before importing from the page', function () {
    $center = testCenter();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['role' => Roles::GeneralAdmin()]));

    $page = Livewire::test(ListInvoices::class)
        ->mountAction('import_legacy_sales')
        ->setActionData([
            'center_id' => $center->id,
            'file' => UploadedFile::fake()->createWithContent('sales.xlsx', file_get_contents(mixedSectionFile())),
        ])
        ->goToNextWizardStep()
        ->assertHasNoActionErrors()
        ->assertSet('legacyPreview.excluded_total', 500)
        ->assertSet('legacyPreview.imported_total', 240);

    expect(Invoice::count())->toBe(0);

    $page->callMountedAction()->assertHasNoActionErrors();

    expect(Invoice::where('center_id', $center->id)->sum('total'))->toEqual(240);
});

it('warns when the dashboard itself sold goods on a day the file sells goods too', function () {
    $center = testCenter();
    $item = InventoryItem::factory()->create(['center_id' => $center->id, 'sale_price' => 60]);

    // 05-10: sold on the dashboard. 05-11: an earlier Java import, which is not the dashboard's.
    foreach (['2024-05-10' => null, '2024-05-11' => 'java:999'] as $day => $legacyKey) {
        Invoice::withoutLockedMonthGuard(fn () => InvoiceItem::withoutLockedMonthGuard(function () use ($center, $item, $day, $legacyKey) {
            $invoice = Invoice::create([
                'center_id' => $center->id, 'number' => Invoice::nextNumberFor($center->id), 'status' => InvoiceStatus::Paid,
                'beneficiary_name' => 'زبون عابر', 'discount' => 0, 'total' => 120, 'legacy_key' => $legacyKey,
                'created_at' => $day.' 12:00:00', 'updated_at' => $day.' 12:00:00',
            ]);
            InvoiceItem::query()->insert([
                'invoice_id' => $invoice->id, 'inventory_item_id' => $item->id, 'quantity' => 2, 'unit_price' => 60, 'line_total' => 120,
            ]);
        }));
    }

    $path = tempnam(sys_get_temp_dir(), 'java-goods').'.xlsx';
    JavaSalesSheet::write($path, [
        [501, '2024-05-10 08:00', 'مشروبات ساخنة', 'شاي', 3, 30, 90],
        [502, '2024-05-11 08:00', 'مشروبات ساخنة', 'شاي', 1, 30, 30],
        [503, '2024-05-12 08:00', 'دخوليات', 'خدمة انترنت', 1, 50, 50],
    ]);

    $preview = app(JavaSalesImporter::class)->preview($path, $center->id);

    expect($preview['item_overlap_days'])->toBe(1)
        ->and($preview['item_overlap_total'])->toBe(120)
        // Only a warning: the goods are still imported.
        ->and($preview['imported_total'])->toBe(170);

    // Leaving the section out clears the warning.
    $without = app(JavaSalesImporter::class)->preview($path, $center->id, [...JavaSalesExporter::ENTRY_SECTIONS, 'مشروبات ساخنة']);

    expect($without['item_overlap_days'])->toBe(0);
});
