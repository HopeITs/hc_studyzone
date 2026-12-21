<?php

use App\Enums\EntryType;
use App\Enums\InvoiceStatus;
use App\Enums\Roles;
use App\Filament\Pages\PointOfSale;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Resources\ServiceResource\Pages\EditService;
use App\Filament\Resources\ServiceResource\RelationManagers\PricesRelationManager;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServicePrice;
use App\Models\StockMovement;
use App\Models\Street;
use App\Models\Student;
use App\Models\StudentEntry;
use App\Models\User;
use App\Services\EntryInvoiceService;
use App\Services\PosService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->center = testCenter();
    $this->staff = User::factory()->create(['role' => Roles::GeneralAdmin()]);
    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    openShift($this->center);

    $street = Street::create(['name' => ['en' => 'Test Street'], 'city_id' => $this->center->city_id]);
    $this->student = Student::factory()->create(['street_id' => $street->id]);

    $category = ServiceCategory::create(['name' => 'خدمة ورقية', 'unit' => 'paper']);

    $this->makeService = function (string $name, string $reference, int $price = 100) use ($category): Service {
        $service = Service::create([
            'category_id' => $category->id,
            'name' => $name,
            'reference_column_name' => $reference,
            'is_active' => true,
        ]);
        ServicePrice::create([
            'service_id' => $service->id,
            'center_id' => $this->center->id,
            'price' => $price,
            'is_active' => true,
            'start_date' => today()->subMonth(),
        ]);

        return $service;
    };

    $this->makePaper = function (Service $service, int $stock): InventoryItem {
        $item = InventoryItem::factory()->create([
            'center_id' => $this->center->id,
            'name' => 'ورق مخزون',
            'category' => 'قرطاسية',
            'service_id' => $service->id,
        ]);
        StockMovement::factory()->create([
            'center_id' => $this->center->id,
            'inventory_item_id' => $item->id,
            'quantity' => $stock,
        ]);

        return $item;
    };

    $this->sell = fn (Service $service, int $quantity = 1, bool $collect = true, ?Student $student = null): Invoice => app(PosService::class)->createInvoice(
        centerId: $this->center->id,
        lines: [['service_id' => $service->id, 'quantity' => $quantity]],
        beneficiaryName: 'زبون',
        studentNumber: null,
        discount: 0,
        note: null,
        collect: $collect,
        userId: $this->staff->id,
        studentId: $student?->id,
    );
});

it('refuses student-only services without a student on the invoices screen', function () {
    $studio = ($this->makeService)('مرسم', 'use_drawer');
    $form = [
        'center_id' => $this->center->id,
        'beneficiary_name' => 'زبون',
        'items' => [['kind' => 'service', 'service_id' => $studio->id, 'quantity' => 1, 'unit_price' => 100]],
    ];

    Livewire::test(CreateInvoice::class)->fillForm($form)->call('create')->assertHasFormErrors(['student_id']);
    expect(Invoice::count())->toBe(0);

    Livewire::test(CreateInvoice::class)
        ->fillForm(['student_id' => (string) $this->student->id] + $form)
        ->call('create')
        ->assertHasNoFormErrors();
    expect(Invoice::sole()->student_id)->toBe((string) $this->student->id);
});

it('collects an old walk-in invoice of a student-only service only after a student is linked', function () {
    $studio = ($this->makeService)('مرسم', 'use_drawer');
    $invoice = Invoice::create([
        'center_id' => $this->center->id,
        'user_id' => $this->staff->id,
        'number' => Invoice::nextNumberFor($this->center->id),
        'beneficiary_name' => 'زبون عابر',
        'discount' => 0,
        'total' => 100,
    ]);
    $invoice->items()->create(['service_id' => $studio->id, 'quantity' => 1, 'unit_price' => 100, 'line_total' => 100]);

    expect(fn () => $invoice->markPaid())->toThrow(ValidationException::class);
    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Unpaid);

    Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()])
        ->call('save')
        ->assertHasFormErrors(['student_id']);

    Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()])
        ->fillForm(['student_id' => (string) $this->student->id])
        ->call('save')
        ->assertHasNoFormErrors();

    $invoice = $invoice->fresh();
    expect($invoice->student_id)->toBe((string) $this->student->id)
        ->and($invoice->beneficiary_name)->toBe($this->student->getFilamentName());

    $invoice->markPaid();
    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Paid);
});

it('does not sell raw materials', function () {
    $sugar = InventoryItem::factory()->create(['center_id' => $this->center->id, 'name' => 'سكر', 'category' => 'مواد أولية']);

    $pos = Livewire::test(PointOfSale::class)->set('centerId', $this->center->id);
    expect($pos->instance()->catalog->pluck('key'))->not->toContain('i-'.$sugar->id)
        ->and($pos->instance()->tabs)->not->toContain('مواد أولية')
        ->and(InvoiceResource::inventoryOptionsFor($this->center->id))->not->toHaveKey($sugar->id);

    expect(fn () => app(PosService::class)->createInvoice(
        $this->center->id,
        [['inventory_item_id' => $sugar->id, 'quantity' => 1]],
        'زبون',
        null,
        0,
        null,
        false,
    ))->toThrow(ValidationException::class);
});

it('keeps the current price until the day a new price starts', function () {
    $service = ($this->makeService)('طباعة', 'use_printer', 100);
    $prices = fn () => ServicePrice::activePricesFor($this->center->id, [$service->id])[$service->id];

    $manager = Livewire::test(PricesRelationManager::class, ['ownerRecord' => $service, 'pageClass' => EditService::class])
        ->callAction(TestAction::make('create')->table(), [
            'center_id' => $this->center->id,
            'price' => 150,
            'start_date' => today()->addDays(5)->toDateString(),
        ])
        ->assertHasNoFormErrors();

    $all = ServicePrice::withoutGlobalScopes()->where('service_id', $service->id)->orderBy('id')->get();
    expect($all)->toHaveCount(2)
        ->and($all[0]->status())->toBe('active')
        ->and($all[1]->status())->toBe('scheduled')
        ->and($prices())->toBe(100)
        ->and($service->getPriceForCenter($this->center->id))->toEqual(100);
    $manager->assertCanSeeTableRecords($all);

    $this->travel(5)->days();
    expect($prices())->toBe(150)
        ->and($service->getPriceForCenter($this->center->id))->toEqual(150)
        ->and($all[0]->status())->toBe('expired')
        ->and($all[1]->status())->toBe('active');
});

it('replaces the price at once when the new one starts today', function () {
    $service = ($this->makeService)('طباعة', 'use_printer', 100);

    Livewire::test(PricesRelationManager::class, ['ownerRecord' => $service, 'pageClass' => EditService::class])
        ->callAction(TestAction::make('create')->table(), [
            'center_id' => $this->center->id,
            'price' => 150,
            'start_date' => today()->toDateString(),
        ])
        ->assertHasNoFormErrors();

    expect(ServicePrice::activePricesFor($this->center->id, [$service->id]))->toBe([$service->id => 150])
        ->and(ServicePrice::withoutGlobalScopes()->where('service_id', $service->id)->where('is_active', true)->count())->toBe(1);
});

it('uses a price whose day has not come when the center has no other', function () {
    $service = ($this->makeService)('طباعة', 'use_printer', 100);
    ServicePrice::withoutGlobalScopes()->update(['start_date' => today()->addDays(5)]);

    expect(ServicePrice::activePricesFor($this->center->id, [$service->id]))->toBe([$service->id => 100]);
});

it('takes linked stationery from the stock when its service is sold, and returns it on cancel', function () {
    $service = ($this->makeService)('ورق ابيض A4', 'stationary');
    $paper = ($this->makePaper)($service, 10);

    $cards = Livewire::test(PointOfSale::class)->set('centerId', $this->center->id)->instance()->catalog;
    expect($cards->firstWhere('key', 's-'.$service->id)['stock'])->toBe(10)
        ->and($cards->firstWhere('key', 'i-'.$paper->id))->toBeNull();

    $invoice = ($this->sell)($service, 4);
    expect($paper->fresh()->current_stock)->toBe(6);

    expect(fn () => ($this->sell)($service, 7))->toThrow(ValidationException::class);
    expect($paper->fresh()->current_stock)->toBe(6);

    $paper->update(['service_id' => null]);
    $invoice->markCancelled();
    expect($paper->fresh()->current_stock)->toBe(10);
});

it('sells an unlinked stationery service without touching the stock', function () {
    $service = ($this->makeService)('كرتون A3', 'stationary');

    expect(($this->sell)($service)->status)->toBe(InvoiceStatus::Paid)
        ->and(StockMovement::count())->toBe(0);
});

it('checks the stock of one item across its lines together', function () {
    $service = ($this->makeService)('ورق ابيض A4', 'stationary');
    $paper = ($this->makePaper)($service, 5);

    expect(fn () => app(PosService::class)->createInvoice(
        $this->center->id,
        [['service_id' => $service->id, 'quantity' => 3], ['inventory_item_id' => $paper->id, 'quantity' => 3]],
        'زبون',
        null,
        0,
        null,
        true,
    ))->toThrow(ValidationException::class);
    expect($paper->fresh()->current_stock)->toBe(5);
});

it('keeps the stock in step with stationery added, changed and removed on an entry', function () {
    $service = ($this->makeService)('ورق ابيض A4', 'stationary');
    $paper = ($this->makePaper)($service, 10);
    $entry = StudentEntry::create([
        'student_id' => $this->student->id,
        'center_id' => $this->center->id,
        'user_id' => $this->staff->id,
        'entry_type' => EntryType::Daily(),
        'entry_time' => now(),
    ]);

    $row = $entry->services()->create(['service_id' => $service->id, 'amount' => 3, 'price_at_time' => 100, 'total' => 300]);
    expect($paper->fresh()->current_stock)->toBe(7);

    app(EntryInvoiceService::class)->sync($entry);
    expect($paper->fresh()->current_stock)->toBe(7);

    $row->refresh()->update(['amount' => 5, 'total' => 500]);
    expect($paper->fresh()->current_stock)->toBe(5);

    // Paid at the point of sale: taken once, not again by the entry invoice.
    ($this->sell)($service, 2, student: $this->student);
    app(EntryInvoiceService::class)->sync($entry);
    expect($paper->fresh()->current_stock)->toBe(3);

    $row->refresh()->delete();
    expect($paper->fresh()->current_stock)->toBe(8);
});
