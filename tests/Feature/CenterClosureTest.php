<?php

use App\Enums\EntryType;
use App\Enums\Roles;
use App\Filament\Resources\CenterClosureResource;
use App\Filament\Resources\CenterClosureResource\Pages\ListCenterClosures;
use App\Models\AdmissionPrice;
use App\Models\Center;
use App\Models\CenterClosure;
use App\Models\LockedMonth;
use App\Models\Street;
use App\Models\Student;
use App\Models\StudentEntry;
use App\Models\StudentSubscription;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->center = testCenter();
    $this->sameCity = Center::factory()->create(['city_id' => $this->center->city_id]);
    $this->otherCenter = testCenter();
    $this->admin = User::factory()->create(['role' => Roles::GeneralAdmin()]);
    $this->actingAs($this->admin);

    $street = Street::create(['name' => ['en' => 'Test Street'], 'city_id' => $this->center->city_id]);
    $this->student = Student::factory()->create(['street_id' => $street->id]);

    // A paid day well in the past, so every visit below is in the past too.
    $this->paid = today()->subMonthsNoOverflow(3)->startOfMonth()->addDays(4);
    AdmissionPrice::schedule(null, EntryType::Monthly, 2000, $this->paid->copy()->subMonth()->toDateString());
});

function closureVisit($test, Center $center, Carbon $day): StudentEntry
{
    return StudentEntry::create([
        'student_id' => $test->student->id,
        'center_id' => $center->id,
        'user_id' => $test->admin->id,
        'entry_type' => EntryType::Monthly(),
        'entry_time' => $day->toDateString().' 10:00:00',
    ]);
}

function closeCenters($test, array $centers, Carbon $from, Carbon $to): CenterClosure
{
    return CenterClosure::store([
        'reason' => 'Holiday',
        'center_ids' => array_map(fn (Center $center): int => $center->id, $centers),
        'starts_on' => $from->toDateString(),
        'ends_on' => $to->toDateString(),
    ]);
}

it('lengthens a paid monthly period by the days its center is closed, and gives them back when removed', function () {
    $first = closureVisit($this, $this->center, $this->paid);
    // One month runs to the day before the same date next month.
    $lastDay = $this->paid->copy()->addMonthNoOverflow()->subDay();
    $afterMonth = closureVisit($this, $this->center, $lastDay->copy()->addDays(2));
    $afterExtension = closureVisit($this, $this->center, $lastDay->copy()->addDays(6));

    expect($afterMonth->fresh()->monthly_status)->toBe('charged');

    // Five closed days in the month: it now runs five days longer.
    $closure = closeCenters($this, [$this->center], $this->paid->copy()->addDays(10), $this->paid->copy()->addDays(14));

    expect($first->fresh()->monthly_status)->toBe('charged')
        ->and($afterMonth->fresh()->monthly_status)->toBe('covered')
        ->and($afterMonth->fresh()->monthly_admission_fee)->toBeNull()
        ->and($afterExtension->fresh()->monthly_status)->toBe('charged')
        ->and($afterExtension->fresh()->monthly_admission_fee)->toBe(2000);

    $closure->remove();

    expect($afterMonth->fresh()->monthly_status)->toBe('charged')
        ->and($afterMonth->fresh()->monthly_admission_fee)->toBe(2000)
        ->and(CenterClosure::count())->toBe(0);
});

it('leaves the subscriptions of centers that were not closed alone', function () {
    closureVisit($this, $this->otherCenter, $this->paid);
    $after = closureVisit($this, $this->otherCenter, $this->paid->copy()->addMonthNoOverflow()->addDay());

    closeCenters($this, [$this->center], $this->paid->copy()->addDays(10), $this->paid->copy()->addDays(14));

    expect($after->fresh()->monthly_status)->toBe('charged');
});

it('lengthens a registered subscription, in every center of its city', function () {
    $end = $this->paid->copy()->addMonthNoOverflow()->subDay();

    $subscription = StudentSubscription::create([
        'student_id' => $this->student->id,
        'center_id' => $this->center->id,
        'amount' => 2000,
        'starts_on' => $this->paid->toDateString(),
        'ends_on' => $end->toDateString(),
        'user_id' => $this->admin->id,
    ]);

    $near = closureVisit($this, $this->sameCity, $end->copy()->addDays(3));

    expect($near->fresh()->monthly_status)->toBe('charged');

    closeCenters($this, [$this->center], $this->paid->copy()->addDays(3), $this->paid->copy()->addDays(6));

    expect($subscription->fresh()->closureDays())->toBe(4)
        ->and($subscription->fresh()->effectiveEndsOn()->toDateString())->toBe($end->copy()->addDays(4)->toDateString())
        ->and($near->fresh()->monthly_status)->toBe('covered')
        // The amount stays on the day it was paid.
        ->and($subscription->fresh()->amount)->toBe(2000);
});

it('lengthens again when the added days run into another closure, and merges overlapping closures', function () {
    $start = Carbon::parse('2026-01-01');
    $end = Carbon::parse('2026-01-31');

    $ranges = [['2026-01-10', '2026-01-14'], ['2026-01-12', '2026-01-15'], ['2026-02-02', '2026-02-04']];

    // 6 days in January (10th to 15th) take the end to Feb 6, which runs over
    // the 3 days closed in February: 9 days in all.
    expect(CenterClosure::extend([['2026-01-10', '2026-01-15'], ['2026-02-02', '2026-02-04']], $start, $end)->toDateString())->toBe('2026-02-09');

    $closure = closeCenters($this, [$this->center], Carbon::parse($ranges[0][0]), Carbon::parse($ranges[0][1]));
    closeCenters($this, [$this->center], Carbon::parse($ranges[1][0]), Carbon::parse($ranges[1][1]));

    expect(CenterClosure::rangesFor($this->center->id))->toBe([['2026-01-10', '2026-01-15']])
        ->and($closure->days())->toBe(5);
});

it('keeps the visits of a locked month as they are', function () {
    closureVisit($this, $this->center, $this->paid);
    $after = closureVisit($this, $this->center, $this->paid->copy()->addMonthNoOverflow()->addDay());

    LockedMonth::create(['year' => $after->entry_time->year, 'month' => $after->entry_time->month, 'is_locked' => true, 'locked_at' => now()]);

    closeCenters($this, [$this->center], $this->paid->copy()->addDays(10), $this->paid->copy()->addDays(14));

    expect($after->fresh()->monthly_status)->toBe('charged');
});

it('refuses a closure with no center or that ends before it starts', function () {
    expect(fn () => closeCenters($this, [], $this->paid, $this->paid))->toThrow(ValidationException::class)
        ->and(fn () => closeCenters($this, [$this->center], $this->paid, $this->paid->copy()->subDay()))->toThrow(ValidationException::class)
        ->and(CenterClosure::count())->toBe(0);
});

it('lets the general admin record a closure for several centers from the page, and no one else', function () {
    Filament::setCurrentPanel('admin');

    Livewire::test(ListCenterClosures::class)
        ->assertOk()
        ->callAction('create', data: [
            'reason' => 'Holiday',
            'center_ids' => [$this->center->id, $this->sameCity->id],
            'starts_on' => $this->paid->toDateString(),
            'ends_on' => $this->paid->copy()->addDays(2)->toDateString(),
        ])
        ->assertHasNoActionErrors();

    $closure = CenterClosure::query()->sole();

    expect($closure->centers()->pluck('centers.id')->sort()->values()->all())->toBe(collect([$this->center->id, $this->sameCity->id])->sort()->values()->all())
        ->and($closure->user_id)->toBe($this->admin->id);

    foreach ([Roles::CityAdmin(), Roles::CenterAdmin(), Roles::Observer()] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role, 'city_id' => $this->center->city_id, 'center_id' => $this->center->id]));

        expect(CenterClosureResource::canViewAny())->toBeFalse()
            ->and(CenterClosureResource::canCreate())->toBeFalse();
    }
});
