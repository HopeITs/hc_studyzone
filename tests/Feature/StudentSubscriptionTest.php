<?php

use App\Enums\EntryType;
use App\Enums\Roles;
use App\Filament\Resources\EntryResource\Pages\ListEntries;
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
use App\Support\MonthlySubscription;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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

    // Every center has a monthly subscription, unless a test says otherwise.
    AdmissionPrice::schedule(null, EntryType::Monthly, 2000, $this->start->toDateString());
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

it('adds a subscription from the student page at the price of the admission categories', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin);

    // The center has its own price; whatever amount the form sends is ignored.
    AdmissionPrice::schedule($this->center->id, EntryType::Monthly, 1750, $this->start->toDateString());

    Livewire::test(SubscriptionsRelationManager::class, [
        'ownerRecord' => $this->student,
        'pageClass' => ViewStudent::class,
    ])
        ->assertOk()
        ->callTableAction('create', data: [
            'center_id' => $this->center->id,
            'amount' => 5,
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

it('offers only the centers that have a monthly subscription, and refuses any other', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin);

    // No default price: only one center has a monthly subscription.
    AdmissionPrice::query()->delete();
    AdmissionPrice::schedule($this->center->id, EntryType::Monthly, 1800, $this->start->toDateString());

    expect(array_keys(SubscriptionsRelationManager::centerOptions($this->start->toDateString())))->toBe([$this->center->id])
        ->and(array_keys(SubscriptionsRelationManager::centerOptions($this->start->copy()->subDay()->toDateString())))->toBe([])
        ->and(fn () => registerSubscription($this, $this->sameCity, 1800))->toThrow(ValidationException::class);

    Livewire::test(SubscriptionsRelationManager::class, [
        'ownerRecord' => $this->student,
        'pageClass' => ViewStudent::class,
    ])
        ->callTableAction('create', data: [
            'center_id' => $this->sameCity->id,
            'starts_on' => $this->start->toDateString(),
            'ends_on' => $this->end->toDateString(),
        ]);

    expect(StudentSubscription::count())->toBe(0);

    $subscription = registerSubscription($this, $this->center, 1800);

    // Moving it to a center without a subscription is refused too.
    expect(fn () => $subscription->update(['center_id' => $this->sameCity->id]))->toThrow(ValidationException::class)
        ->and($subscription->fresh()->center_id)->toBe($this->center->id);
});

it('follows a corrected or new monthly price, like the monthly visits do', function () {
    $subscription = registerSubscription($this, $this->center, 2000);
    $elsewhere = registerSubscription($this, $this->otherCity, 2000);

    // The default price is corrected: every subscription under it follows.
    AdmissionPrice::query()->sole()->correct(2500, null);

    expect($subscription->fresh()->amount)->toBe(2500)
        ->and($elsewhere->fresh()->amount)->toBe(2500);

    // One center gets its own price from the same day: only its subscription changes.
    AdmissionPrice::schedule($this->center->id, EntryType::Monthly, 1800, $this->start->toDateString());

    expect($subscription->fresh()->amount)->toBe(1800)
        ->and($elsewhere->fresh()->amount)->toBe(2500);
});

it('covers up to the same date next month, whatever visits came before the payment', function () {
    $this->travelTo(Carbon::parse('2026-12-21 12:00:00'));
    AdmissionPrice::query()->delete();
    AdmissionPrice::schedule(null, EntryType::Monthly, 2000, '2026-11-01');

    // Visits of the previous subscription, recorded before subscriptions were tracked.
    $old = subscriptionVisit($this, $this->center, '2026-11-03 10:00:00');
    $paid = subscriptionVisit($this, $this->center, '2026-11-07 10:00:00');
    DB::table('student_entries')->whereIn('id', [$old->id, $paid->id])->update(['monthly_status' => null, 'monthly_admission_fee' => null]);

    $inside = subscriptionVisit($this, $this->center, '2026-12-04 10:00:00');
    $lastDay = subscriptionVisit($this, $this->center, '2026-12-07 10:00:00');
    $next = subscriptionVisit($this, $this->center, '2026-12-08 10:00:00');

    // The month was counted from the old visit, not from the payment.
    expect($inside->fresh()->monthly_status)->toBe('charged');

    $start = Carbon::parse('2026-11-07');
    registerSubscription($this, $this->center, 2000, $start, MonthlySubscription::coveredUntil($start));

    expect($inside->fresh()->monthly_status)->toBe('covered')
        ->and($lastDay->fresh()->monthly_status)->toBe('covered')
        ->and($next->fresh()->monthly_status)->toBe('charged')
        ->and($next->fresh()->monthly_admission_fee)->toBe(2000)
        ->and($old->fresh()->registered_payment)->toBeNull()
        ->and($paid->fresh()->registered_payment)->toBe(2000);

    // One subscription in November, one in December.
    $income = fn (string $from, string $to): int => app(FinanceReportService::class)->unifiedTotals([
        'from' => $from, 'to' => $to, 'center_ids' => [$this->center->id], 'category' => 'admission_monthly',
    ])['income'];

    expect($income('2026-11-01', '2026-11-30'))->toBe(2000)
        ->and($income('2026-12-01', '2026-12-21'))->toBe(2000);
});

it('shows the visit a registered subscription was paid on as paid, with its amount', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin);

    registerSubscription($this, $this->center, 2000);
    $paid = subscriptionVisit($this, $this->center, $this->start->toDateString().' 00:01:00');
    $again = subscriptionVisit($this, $this->center, $this->start->toDateString().' 00:02:00');

    expect(MonthlySubscription::typeLabel($paid->fresh()))->toBe(__('general.admission_categories.monthly_charged'))
        ->and($paid->fresh()->admission_fee)->toBe(2000)
        ->and($paid->fresh()->total_amount)->toBe(2000)
        ->and(MonthlySubscription::typeLabel($again->fresh()))->toBe(__('general.admission_categories.monthly_covered'))
        ->and($again->fresh()->admission_fee)->toBeNull();

    $dates = ['from' => $this->start->toDateString().' 00:00:00', 'to' => today()->endOfDay()->toDateTimeString()];

    Livewire::test(ListEntries::class)
        ->set('tableFilters.entry_time', $dates)
        ->set('tableFilters.monthly_status.value', 'charged')
        ->assertCanSeeTableRecords([$paid])
        ->assertCanNotSeeTableRecords([$again])
        ->set('tableFilters.monthly_status.value', 'covered')
        ->assertCanSeeTableRecords([$again])
        ->assertCanNotSeeTableRecords([$paid]);
});
