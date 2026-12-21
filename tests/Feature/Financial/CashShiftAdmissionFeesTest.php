<?php

use App\Enums\EntryType;
use App\Enums\Roles;
use App\Models\CashShift;
use App\Models\Center;
use App\Models\Invoice;
use App\Models\Street;
use App\Models\Student;
use App\Models\StudentEntry;
use App\Models\User;
use App\Support\MonthlySubscription;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 18)->setTime(20, 0));

    $this->center = testCenter();
    $this->manager = User::factory()->create([
        'role' => Roles::CenterAdmin(),
        'city_id' => $this->center->city_id,
        'center_id' => $this->center->id,
    ]);
    $street = Street::create(['name' => ['en' => 'Test Street'], 'city_id' => $this->center->city_id]);
    $this->student = Student::factory()->create(['street_id' => $street->id]);
});

/** A visit at $time with its fees set outright, so the sums are exact. */
function sfEntry($test, string $time, EntryType $type, array $fees, ?Center $center = null): StudentEntry
{
    $entry = StudentEntry::create([
        'student_id' => $test->student->id,
        'center_id' => ($center ?? $test->center)->id,
        'user_id' => $test->manager->id,
        'entry_type' => $type(),
        'entry_time' => $time,
        'discount_note' => $type === EntryType::Free ? 'test' : null,
    ]);

    DB::table('student_entries')->where('id', $entry->id)->update(array_merge([
        'daily_admission_fee' => null,
        'monthly_admission_fee' => null,
        'monthly_status' => null,
    ], $fees));

    return $entry;
}

function sfShift(Center $center, User $user, string $openedAt, ?string $closedAt = null): CashShift
{
    return CashShift::factory()->create([
        'center_id' => $center->id,
        'user_id' => $user->id,
        'opening_cash' => 0,
        'opened_at' => $openedAt,
        'closed_at' => $closedAt,
        'status' => $closedAt === null ? 'open' : 'closed',
    ]);
}

it('adds the entry fees taken at the door to the shift\'s cash', function () {
    $shift = sfShift($this->center, $this->manager, '2026-12-18 09:35:00');

    Invoice::factory()->paid()->create([
        'center_id' => $this->center->id,
        'user_id' => $this->manager->id,
        'shift_id' => $shift->id,
        'total' => 4450,
    ]);

    sfEntry($this, '2026-12-18 10:00:00', EntryType::Daily, ['daily_admission_fee' => 100]);
    sfEntry($this, '2026-12-18 16:40:00', EntryType::Daily, ['daily_admission_fee' => 100]);
    // A charged monthly visit counts; a covered one and a free one carry nothing.
    $charged = sfEntry($this, '2026-12-18 11:00:00', EntryType::Monthly, []);
    $covered = sfEntry($this, '2026-12-18 12:00:00', EntryType::Monthly, []);
    sfEntry($this, '2026-12-18 13:00:00', EntryType::Free, []);

    // Each monthly visit re-settles the month, so the fees are set once all exist.
    DB::table('student_entries')->where('id', $charged->id)
        ->update(['monthly_admission_fee' => 1500, 'monthly_status' => MonthlySubscription::CHARGED]);
    DB::table('student_entries')->where('id', $covered->id)
        ->update(['monthly_admission_fee' => 1500, 'monthly_status' => MonthlySubscription::COVERED]);

    $shift->refresh();

    expect($shift->computed_invoice_income)->toBe(4450)
        ->and($shift->computed_admission_fees)->toBe(1700)
        ->and($shift->computed_cash_income)->toBe(6150)
        ->and($shift->expected_cash)->toBe(6150);
});

it('counts visits taken before the drawer was opened that day', function () {
    $shift = sfShift($this->center, $this->manager, '2026-12-18 09:35:00');

    sfEntry($this, '2026-12-18 08:50:00', EntryType::Daily, ['daily_admission_fee' => 100]);

    expect($shift->fresh()->computed_admission_fees)->toBe(100);
});

it('ignores other centers and other days', function () {
    $shift = sfShift($this->center, $this->manager, '2026-12-18 09:35:00');
    $other = testCenter();

    sfEntry($this, '2026-12-18 10:00:00', EntryType::Daily, ['daily_admission_fee' => 100], $other);
    sfEntry($this, '2026-12-17 18:00:00', EntryType::Daily, ['daily_admission_fee' => 100]);

    expect($shift->fresh()->computed_admission_fees)->toBe(0);
});

it('splits a day between two shifts without counting a visit twice', function () {
    $morning = sfShift($this->center, $this->manager, '2026-12-18 08:00:00', '2026-12-18 14:00:00');
    $evening = sfShift($this->center, $this->manager, '2026-12-18 14:05:00');

    sfEntry($this, '2026-12-18 09:00:00', EntryType::Daily, ['daily_admission_fee' => 100]);
    sfEntry($this, '2026-12-18 14:00:00', EntryType::Daily, ['daily_admission_fee' => 100]);
    sfEntry($this, '2026-12-18 14:02:00', EntryType::Daily, ['daily_admission_fee' => 100]);
    sfEntry($this, '2026-12-18 17:00:00', EntryType::Daily, ['daily_admission_fee' => 100]);

    expect($morning->fresh()->computed_admission_fees)->toBe(200)
        ->and($evening->fresh()->computed_admission_fees)->toBe(200);
});

it('keeps counting while a shift stays open over several days', function () {
    $shift = sfShift($this->center, $this->manager, '2026-12-16 11:00:00');

    sfEntry($this, '2026-12-16 12:00:00', EntryType::Daily, ['daily_admission_fee' => 100]);
    sfEntry($this, '2026-12-18 12:00:00', EntryType::Daily, ['daily_admission_fee' => 100]);

    expect($shift->fresh()->computed_admission_fees)->toBe(200);
});

it('counts entry-service invoices made while no shift was open, once', function () {
    $entry = sfEntry($this, '2026-12-18 08:50:00', EntryType::Free, []);

    // Internet added on the entry screen before the drawer was opened.
    $early = Invoice::factory()->paid()->create([
        'center_id' => $this->center->id,
        'user_id' => $this->manager->id,
        'entry_id' => $entry->id,
        'shift_id' => null,
        'total' => 50,
    ]);
    DB::table('invoices')->where('id', $early->id)->update(['created_at' => '2026-12-18 08:55:00']);

    // An unlinked invoice that is not an entry invoice, and one of another day, stay out.
    Invoice::factory()->paid()->create(['center_id' => $this->center->id, 'user_id' => $this->manager->id, 'shift_id' => null, 'total' => 999]);
    $old = Invoice::factory()->paid()->create([
        'center_id' => $this->center->id,
        'user_id' => $this->manager->id,
        'entry_id' => $entry->id,
        'shift_id' => null,
        'total' => 777,
    ]);
    DB::table('invoices')->where('id', $old->id)->update(['created_at' => '2026-12-17 12:00:00']);

    $shift = sfShift($this->center, $this->manager, '2026-12-18 09:35:00');

    expect($shift->fresh()->computed_invoice_income)->toBe(50);
});

it('adds the monthly subscriptions registered during the shift', function () {
    $shift = sfShift($this->center, $this->manager, '2026-12-18 09:35:00');
    $other = testCenter();

    foreach ([
        [$this->center->id, 1500, '2026-12-18 10:00:00'],
        [$this->center->id, 2000, '2026-12-17 10:00:00'],
        [$other->id, 1500, '2026-12-18 10:00:00'],
    ] as [$centerId, $amount, $at]) {
        DB::table('student_subscriptions')->insert([
            'student_id' => $this->student->id,
            'center_id' => $centerId,
            'amount' => $amount,
            'starts_on' => '2026-12-18',
            'ends_on' => '2027-01-17',
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    expect($shift->fresh()->computed_subscription_income)->toBe(1500)
        ->and($shift->fresh()->computed_cash_income)->toBe(1500);
});

it('leaves out old subscriptions entered late during the shift', function () {
    $shift = sfShift($this->center, $this->manager, '2026-12-18 09:35:00');

    foreach ([
        ['2026-11-07', '2026-12-07', 2000], // paid last month, entered today
        ['2026-12-17', '2027-01-17', 2000], // paid yesterday, entered today
        ['2026-12-18', '2027-01-18', 1500], // paid today
        ['2026-12-20', '2027-01-20', 300], // paid today, starts later
    ] as [$start, $end, $amount]) {
        DB::table('student_subscriptions')->insert([
            'student_id' => $this->student->id,
            'center_id' => $this->center->id,
            'amount' => $amount,
            'starts_on' => $start,
            'ends_on' => $end,
            'created_at' => '2026-12-18 10:00:00',
            'updated_at' => '2026-12-18 10:00:00',
        ]);
    }

    expect($shift->fresh()->computed_subscription_income)->toBe(1800);

    $shift->fresh()->close(1800);

    expect($shift->fresh()->cash_income)->toBe(1800)
        ->and($shift->fresh()->difference)->toBe(0);
});

it('snapshots the entry fees on close and stops at the closing time', function () {
    $shift = CashShift::open($this->center->id, $this->manager->id, 0);

    Invoice::factory()->paid()->create([
        'center_id' => $this->center->id,
        'user_id' => $this->manager->id,
        'shift_id' => $shift->id,
        'total' => 450,
    ]);
    sfEntry($this, '2026-12-18 19:00:00', EntryType::Daily, ['daily_admission_fee' => 100]);
    // Later the same evening, after the close: belongs to the next shift.
    sfEntry($this, '2026-12-18 21:00:00', EntryType::Daily, ['daily_admission_fee' => 100]);

    $shift->close(550);

    expect($shift->fresh()->cash_income)->toBe(550)
        ->and($shift->fresh()->difference)->toBe(0);
});
