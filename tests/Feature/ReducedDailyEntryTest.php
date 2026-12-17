<?php

use App\Enums\EntryType;
use App\Enums\Roles;
use App\Filament\Resources\DiscountReasonResource;
use App\Models\AdmissionPrice;
use App\Models\DiscountReason;
use App\Support\DiscountReasonField;
use App\Models\Street;
use App\Models\Student;
use App\Models\StudentEntry;
use App\Models\User;
use App\Services\FinanceReportService;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->center = testCenter();
    $this->other = testCenter();
    $this->admin = User::factory()->create(['role' => Roles::GeneralAdmin()]);
    $street = Street::create(['name' => ['en' => 'Test Street'], 'city_id' => $this->center->city_id]);
    $this->student = Student::factory()->create(['street_id' => $street->id]);
});

function reducedVisit($test, $center, EntryType $type, string $date, array $reason = []): StudentEntry
{
    return StudentEntry::create([
        'student_id' => $test->student->id,
        'center_id' => $center->id,
        'user_id' => $test->admin->id,
        'entry_type' => $type->value,
        'entry_time' => $date.' 10:00:00',
        // A reduced or free visit gives a reason; the first one of its kind by default.
        ...(DiscountReason::kindFor($type->value) !== null && $reason === []
            ? ['discount_reason_id' => DiscountReason::query()->where('kind', DiscountReason::kindFor($type->value))->orderBy('id')->value('id')]
            : $reason),
    ]);
}

it('starts with the three discount reasons', function () {
    expect(DiscountReason::query()->where('kind', DiscountReason::KIND_REDUCED)->orderBy('name')->pluck('name')->all())
        ->toBe(collect(['دعم الشبيبة المسيحية', 'دعم من المركز', 'طلاب ملتزمين'])->sort()->values()->all());
});

it('requires a reason or an «other» note on a reduced daily visit', function () {
    AdmissionPrice::schedule(null, EntryType::DailyReduced, 50, today()->startOfMonth()->toDateString());
    $today = today()->toDateString();
    $reason = DiscountReason::query()->where('name', 'دعم من المركز')->firstOrFail();

    expect(fn () => reducedVisit($this, $this->center, EntryType::DailyReduced, $today, ['discount_reason_id' => null]))
        ->toThrow(ValidationException::class);

    $listed = reducedVisit($this, $this->center, EntryType::DailyReduced, $today, ['discount_reason_id' => $reason->id, 'discount_note' => 'ignored']);
    $other = reducedVisit($this, $this->center, EntryType::DailyReduced, $today, ['discount_note' => '  منحة جامعة  ']);
    $daily = reducedVisit($this, $this->center, EntryType::Daily, $today, ['discount_reason_id' => $reason->id]);

    expect($listed->discount_note)->toBeNull()
        ->and($listed->discountReasonLabel())->toBe('دعم من المركز')
        ->and($other->discount_reason_id)->toBeNull()
        ->and($other->discountReasonLabel())->toBe('أخرى: منحة جامعة')
        ->and($daily->discount_reason_id)->toBeNull()
        ->and($daily->discountReasonLabel())->toBeNull();
});

it('lets the general admin manage the reasons, and keeps a reason in use', function () {
    AdmissionPrice::schedule(null, EntryType::DailyReduced, 50, today()->startOfMonth()->toDateString());
    $used = DiscountReason::query()->where('name', 'طلاب ملتزمين')->firstOrFail();
    $unused = DiscountReason::create(['name' => 'منحة']);
    reducedVisit($this, $this->center, EntryType::DailyReduced, today()->toDateString(), ['discount_reason_id' => $used->id]);

    $this->actingAs($this->admin);

    expect(DiscountReasonResource::canViewAny())->toBeTrue()
        ->and(DiscountReasonResource::canDelete($used))->toBeFalse()
        ->and(DiscountReasonResource::canDelete($unused))->toBeTrue();

    $used->update(['is_active' => false]);

    expect(DiscountReason::options(DiscountReason::KIND_REDUCED))->not->toHaveKey($used->id)
        ->and(DiscountReason::options(DiscountReason::KIND_REDUCED, $used->id))->toHaveKey($used->id);

    $this->actingAs(User::factory()->create(['role' => Roles::CenterAdmin()]));

    expect(DiscountReasonResource::canViewAny())->toBeFalse();
});

it('maps the «other» choice of the entry form to a note without a reason', function () {
    expect(DiscountReasonField::attributes(['discount_reason' => DiscountReasonField::OTHER, 'discount_note' => 'x']))
        ->toBe(['discount_reason_id' => null, 'discount_note' => 'x'])
        ->and(DiscountReasonField::attributes(['discount_reason' => '3', 'discount_note' => 'x']))
        ->toBe(['discount_reason_id' => 3, 'discount_note' => null])
        ->and(DiscountReasonField::attributes([]))
        ->toBe(['discount_reason_id' => null, 'discount_note' => null]);
});

it('charges the reduced price to a reduced daily visit and the regular price to a daily one', function () {
    $start = today()->startOfMonth()->toDateString();
    AdmissionPrice::schedule($this->center->id, EntryType::Daily, 100, $start);
    AdmissionPrice::schedule($this->center->id, EntryType::DailyReduced, 50, $start);

    expect(reducedVisit($this, $this->center, EntryType::Daily, today()->toDateString())->daily_admission_fee)->toBe(100)
        ->and(reducedVisit($this, $this->center, EntryType::DailyReduced, today()->toDateString())->daily_admission_fee)->toBe(50);
});

it('refuses a reduced daily visit in a center without a reduced price', function () {
    AdmissionPrice::schedule($this->center->id, EntryType::DailyReduced, 50, today()->startOfMonth()->toDateString());

    expect(fn () => reducedVisit($this, $this->other, EntryType::DailyReduced, today()->toDateString()))
        ->toThrow(ValidationException::class);
});

it('offers the reduced daily type in the entry form only where it has a price', function () {
    AdmissionPrice::schedule($this->center->id, EntryType::DailyReduced, 50, today()->startOfMonth()->toDateString());

    $reduced = EntryType::DailyReduced->value;

    expect(AdmissionPrice::entryTypeOptions($this->center->id, now()))->toHaveKey($reduced)
        ->and(AdmissionPrice::entryTypeOptions($this->other->id, now()))->not->toHaveKey($reduced)
        ->and(AdmissionPrice::entryTypeOptions($this->other->id, now(), $reduced))->toHaveKey($reduced);
});

it('recalculates only the reduced visits when the reduced price changes', function () {
    $start = today()->startOfMonth()->toDateString();
    AdmissionPrice::schedule(null, EntryType::Daily, 100, $start);
    $reducedPrice = AdmissionPrice::schedule(null, EntryType::DailyReduced, 50, $start);

    $daily = reducedVisit($this, $this->center, EntryType::Daily, today()->toDateString());
    $reduced = reducedVisit($this, $this->center, EntryType::DailyReduced, today()->toDateString());

    $reducedPrice->correct(60, null);

    expect($daily->fresh()->daily_admission_fee)->toBe(100)
        ->and($reduced->fresh()->daily_admission_fee)->toBe(60);
});

it('reports the reduced daily fees apart from the regular ones', function () {
    $day = today()->startOfMonth()->toDateString();
    AdmissionPrice::schedule(null, EntryType::Daily, 100, $day);
    AdmissionPrice::schedule(null, EntryType::DailyReduced, 50, $day);

    reducedVisit($this, $this->center, EntryType::Daily, $day);
    reducedVisit($this, $this->center, EntryType::DailyReduced, $day);
    reducedVisit($this, $this->center, EntryType::DailyReduced, $day);

    $reports = app(FinanceReportService::class);
    $filters = ['from' => $day, 'to' => today()->toDateString(), 'center_ids' => [$this->center->id]];

    expect($reports->unifiedTotals($filters)['income'])->toBe(200)
        ->and($reports->unifiedTotals($filters + ['category' => 'admission_daily'])['income'])->toBe(100)
        ->and($reports->unifiedTotals($filters + ['category' => 'admission_daily_reduced'])['income'])->toBe(100);

    $rows = collect($reports->unifiedRows($filters)->items());

    expect($rows)->toHaveCount(2)
        ->and($rows->sum('amount'))->toBe(200);
});
