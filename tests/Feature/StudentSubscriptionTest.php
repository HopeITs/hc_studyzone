<?php

use App\Enums\EntryType;
use App\Enums\Roles;
use App\Filament\Resources\StudentResource\Pages\ViewStudent;
use App\Filament\Resources\StudentResource\RelationManagers\SubscriptionsRelationManager;
use App\Models\AdmissionPrice;
use App\Models\Center;
use App\Models\LockedMonth;
use App\Models\Street;
use App\Models\Student;
use App\Models\StudentEntry;
use App\Models\StudentSubscription;
use App\Models\User;
use App\Services\FinanceReportService;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->center = testCenter();
    $this->sameCity = Center::factory()->create(['city_id' => $this->center->city_id]);
    $this->otherCity = testCenter();
    $this->admin = User::factory()->create(['role' => Roles::GeneralAdmin()]);
    $street = Street::create(['name' => ['en' => 'Test Street'], 'city_id' => $this->center->city_id]);
    $this->student = Student::factory()->create(['street_id' => $street->id]);
    $this->start = today()->startOfMonth();
    $this->end = today()->endOfMonth()->startOfDay();
});

function subscriptionVisit($test, Center $center, string $time): StudentEntry
{
    return StudentEntry::create([
        'student_id' => $test->student->id,
        'center_id' => $center->id,
        'user_id' => $test->admin->id,
        'entry_type' => EntryType::Monthly(),
        'entry_time' => $time,
    ]);
}

function registerSubscription($test, Center $center, int $amount, $from = null, $to = null): StudentSubscription
{
    return StudentSubscription::create([
        'student_id' => $test->student->id,
        'center_id' => $center->id,
        'amount' => $amount,
        'starts_on' => ($from ?? $test->start)->toDateString(),
        'ends_on' => ($to ?? $test->end)->toDateString(),
        'user_id' => $test->admin->id,
    ]);
}

it('covers the monthly visits of the student in every center of the city, not in another city', function () {
    AdmissionPrice::schedule(null, EntryType::Monthly, 2000, $this->start->toDateString());
    registerSubscription($this, $this->center, 1500);

    $here = subscriptionVisit($this, $this->center, $this->start->toDateString().' 09:00:00');
    $near = subscriptionVisit($this, $this->sameCity, $this->start->toDateString().' 11:00:00');
    $far = subscriptionVisit($this, $this->otherCity, $this->start->toDateString().' 13:00:00');

    expect($here->fresh()->monthly_status)->toBe('covered')
        ->and($here->fresh()->monthly_admission_fee)->toBeNull()
        ->and($near->fresh()->monthly_status)->toBe('covered')
        ->and($near->fresh()->monthly_admission_fee)->toBeNull()
        ->and($far->fresh()->monthly_status)->toBe('charged')
        ->and($far->fresh()->monthly_admission_fee)->toBe(2000);
});

it('replaces the automatic fee with the registered amount, and gives it back when deleted', function () {
    AdmissionPrice::schedule(null, EntryType::Monthly, 2000, $this->start->toDateString());
    $visit = subscriptionVisit($this, $this->center, $this->start->toDateString().' 09:00:00');

    $reports = app(FinanceReportService::class);
    $filters = [
        'from' => $this->start->toDateString(),
        'to' => $this->end->toDateString(),
        'center_ids' => [$this->center->id],
        'category' => 'admission_monthly',
    ];

    expect($visit->fresh()->monthly_admission_fee)->toBe(2000)
        ->and($reports->unifiedTotals($filters)['income'])->toBe(2000);

    $subscription = registerSubscription($this, $this->center, 1500);

    expect($visit->fresh()->monthly_status)->toBe('covered')
        ->and($visit->fresh()->monthly_admission_fee)->toBeNull()
        ->and($reports->unifiedTotals($filters)['income'])->toBe(1500)
        ->and(collect($reports->unifiedRows($filters)->items())->sum('amount'))->toBe(1500)
        ->and($reports->unifiedTotals(['category' => 'admission_daily'] + $filters)['income'])->toBe(0)
        ->and($reports->unifiedTotals(['center_ids' => [$this->sameCity->id]] + $filters)['income'])->toBe(0);

    $subscription->delete();

    expect($visit->fresh()->monthly_status)->toBe('charged')
        ->and($visit->fresh()->monthly_admission_fee)->toBe(2000)
        ->and($reports->unifiedTotals($filters)['income'])->toBe(2000);
});

it('refuses a subscription that overlaps another one of the student in the same city', function () {
    registerSubscription($this, $this->center, 1500);

    expect(fn () => registerSubscription($this, $this->sameCity, 1500, $this->end, $this->end->copy()->addMonth()))
        ->toThrow(ValidationException::class)
        ->and(fn () => registerSubscription($this, $this->center, 1500, $this->end, $this->start))
        ->toThrow(ValidationException::class);

    // Another city is another subscription, and the next period follows on.
    registerSubscription($this, $this->otherCity, 1500);
    registerSubscription($this, $this->center, 1500, $this->end->copy()->addDay(), $this->end->copy()->addMonth());

    expect(StudentSubscription::count())->toBe(3);
});

it('keeps a locked month closed to adding, changing and deleting subscriptions', function () {
    $subscription = registerSubscription($this, $this->center, 1500);

    LockedMonth::create(['year' => today()->year, 'month' => today()->month, 'is_locked' => true, 'locked_at' => now()]);

    expect(fn () => registerSubscription($this, $this->otherCity, 1500))->toThrow(ValidationException::class)
        ->and(fn () => $subscription->update(['amount' => 10]))->toThrow(ValidationException::class)
        ->and(fn () => $subscription->delete())->toThrow(ValidationException::class)
        ->and($subscription->fresh()->amount)->toBe(1500);
});

it('adds a subscription from the student page with amount, start and end', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin);

    Livewire::test(SubscriptionsRelationManager::class, [
        'ownerRecord' => $this->student,
        'pageClass' => ViewStudent::class,
    ])
        ->assertOk()
        ->callTableAction('create', data: [
            'center_id' => $this->center->id,
            'amount' => 1750,
            'starts_on' => $this->start->toDateString(),
            'ends_on' => $this->end->toDateString(),
        ])
        ->assertHasNoActionErrors();

    $subscription = $this->student->subscriptions()->sole();

    expect($subscription->amount)->toBe(1750)
        ->and($subscription->center_id)->toBe($this->center->id)
        ->and($subscription->starts_on->toDateString())->toBe($this->start->toDateString())
        ->and($subscription->ends_on->toDateString())->toBe($this->end->toDateString())
        ->and($subscription->user_id)->toBe($this->admin->id);
});

it('lets a center admin register subscriptions in their own center only', function () {
    $this->actingAs(User::factory()->create([
        'role' => Roles::CenterAdmin(),
        'center_id' => $this->center->id,
        'city_id' => $this->center->city_id,
    ]));

    expect(SubscriptionsRelationManager::allowsCenter($this->center->id))->toBeTrue()
        ->and(SubscriptionsRelationManager::allowsCenter($this->sameCity->id))->toBeFalse()
        ->and(array_keys(SubscriptionsRelationManager::centerOptions()))->toBe([$this->center->id]);
});
