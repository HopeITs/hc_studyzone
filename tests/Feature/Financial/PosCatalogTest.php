<?php

use App\Enums\EntryType;
use App\Enums\Roles;
use App\Filament\Pages\PointOfSale;
use App\Filament\Resources\StudentResource;
use App\Models\AdmissionPrice;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServicePrice;
use App\Models\Street;
use App\Models\Student;
use App\Models\User;
use App\Services\PosService;
use App\Support\PosCatalog;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->center = testCenter();
    $this->staff = User::factory()->create(['role' => Roles::GeneralAdmin()]);
    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $category = ServiceCategory::create(['name' => 'خدمة ورقية', 'unit' => 'paper']);

    $this->makeService = function (string $name, ?string $reference) use ($category): Service {
        $service = Service::create([
            'category_id' => $category->id,
            'name' => $name,
            'reference_column_name' => $reference,
            'is_active' => true,
        ]);
        ServicePrice::create([
            'service_id' => $service->id,
            'center_id' => $this->center->id,
            'price' => 100,
            'is_active' => true,
            'start_date' => today(),
        ]);

        return $service;
    };
});

it('sorts services by their reference and items by their category, new ones included', function () {
    $printing = ($this->makeService)('طباعة A4', 'use_printer');
    $internet = ($this->makeService)('انترنت', 'use_internet');
    $newService = ($this->makeService)('خدمة جديدة', null);
    $tea = InventoryItem::factory()->create(['center_id' => $this->center->id, 'name' => 'شاي', 'category' => 'مشروبات ساخنة']);
    $chips = InventoryItem::factory()->create(['center_id' => $this->center->id, 'name' => 'شيبس', 'category' => 'مأكولات']);
    $other = InventoryItem::factory()->create(['center_id' => $this->center->id, 'name' => 'مناديل', 'category' => 'أخرى']);

    $pos = Livewire::test(PointOfSale::class)->set('centerId', $this->center->id);

    $keys = fn () => $pos->instance()->catalog->pluck('key')->all();

    $pos->set('activeTab', PosCatalog::PRINTING);
    expect($keys())->toBe(['s-'.$printing->id]);

    $pos->set('activeTab', PosCatalog::SERVICES);
    expect($keys())->toEqualCanonicalizing(['s-'.$internet->id, 's-'.$newService->id]);

    $pos->set('activeTab', PosCatalog::DRINKS);
    expect($keys())->toBe(['i-'.$tea->id]);

    $pos->set('activeTab', PosCatalog::FOOD);
    expect($keys())->toBe(['i-'.$chips->id]);

    expect($pos->instance()->tabs)->toContain('أخرى');
    $pos->set('activeTab', 'أخرى');
    expect($keys())->toBe(['i-'.$other->id]);

    $pos->set('activeTab', 'all');
    expect($pos->instance()->catalog)->toHaveCount(6);
});

it('lists every admission category and ties an admission to a registered student', function () {
    AdmissionPrice::schedule(null, EntryType::Daily, 500, today()->toDateString());

    $pos = Livewire::test(PointOfSale::class)
        ->set('centerId', $this->center->id)
        ->set('activeTab', PosCatalog::ADMISSIONS);

    // The reduced daily entry is offered only where it has a price today:
    // every other category shows, priced or not.
    $cards = $pos->instance()->catalog;
    expect($cards)->toHaveCount(count(EntryType::cases()) - 1)
        ->and($cards->firstWhere('key', 'a-'.EntryType::DailyReduced()))->toBeNull()
        ->and($cards->firstWhere('key', 'a-'.EntryType::Daily())['unit_price'])->toBe(500)
        ->and($cards->firstWhere('key', 'a-'.EntryType::Free())['unit_price'])->toBe(0)
        ->and($cards->firstWhere('key', 'a-'.EntryType::Course())['unit_price'])->toBeNull();

    AdmissionPrice::schedule($this->center->id, EntryType::DailyReduced, 300, today()->toDateString());

    $priced = Livewire::test(PointOfSale::class)
        ->set('centerId', $this->center->id)
        ->set('activeTab', PosCatalog::ADMISSIONS)
        ->instance()->catalog;
    expect($priced)->toHaveCount(count(EntryType::cases()))
        ->and($priced->firstWhere('key', 'a-'.EntryType::DailyReduced())['unit_price'])->toBe(300);

    $street = Street::create(['name' => ['en' => 'Test Street'], 'city_id' => $this->center->city_id]);
    $student = Student::factory()->create(['street_id' => $street->id, 'religion' => 1, 'nationality' => 'other']);

    $pos->call('addToCart', 'a-'.EntryType::Event())
        ->assertSet('admissionType', EntryType::Event())
        ->assertSet('beneficiaryType', 'student')
        ->assertSet('cart', [])
        ->call('chooseBeneficiaryType', 'walk_in')
        ->assertSet('beneficiaryType', 'student')
        ->call('selectStudent', (string) $student->id)
        ->assertSee('entry_type='.EntryType::Event());
});

it('sells student-only services to registered students only', function (string $name, string $reference) {
    $service = ($this->makeService)($name, $reference);

    Livewire::test(PointOfSale::class)
        ->set('centerId', $this->center->id)
        ->call('addToCart', 's-'.$service->id)
        ->assertSet('beneficiaryType', 'student')
        ->call('chooseBeneficiaryType', 'walk_in')
        ->assertSet('beneficiaryType', 'student')
        ->call('saveUnpaid');

    expect(Invoice::count())->toBe(0);

    expect(fn () => app(PosService::class)->createInvoice(
        centerId: $this->center->id,
        lines: [['service_id' => $service->id, 'quantity' => 1]],
        beneficiaryName: 'زبون',
        studentNumber: null,
        discount: 0,
        note: null,
        collect: false,
        userId: $this->staff->id,
    ))->toThrow(ValidationException::class);
})->with([
    'internet' => ['انترنت', 'use_internet'],
    'hall booking' => ['حجز قاعة', 'reservation'],
    'drafting table' => ['مرسم', 'use_drawer'],
    'micro motor' => ['ميكراتور', 'use_mecrator'],
]);

// Only the general admin can open the POS today, and they may always add
// students, so the "no permission" note cannot be reached from the page yet.
it('offers to register a new student when the search finds nobody', function () {
    Livewire::test(PointOfSale::class)
        ->set('centerId', $this->center->id)
        ->call('chooseBeneficiaryType', 'student')
        ->set('studentSearch', 'اسم غير موجود')
        ->assertSee(__('pos.messages.no_students_found'))
        ->assertSee(__('pos.new_student.register'))
        ->assertSee(StudentResource::getUrl('create'));
});

it('warns but allows printing for a walk-in customer', function () {
    $printing = ($this->makeService)('طباعة A4', 'use_printer');

    Livewire::test(PointOfSale::class)
        ->set('centerId', $this->center->id)
        ->call('addToCart', 's-'.$printing->id)
        ->assertSet('beneficiaryType', 'walk_in')
        ->assertSee(__('pos.messages.printing_prefers_student'))
        ->call('saveUnpaid')
        ->assertActionMounted('confirmNoEntry')
        ->callMountedAction();

    expect(Invoice::sole()->student_id)->toBeNull();
});
