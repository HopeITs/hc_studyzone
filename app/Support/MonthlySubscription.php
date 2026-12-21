<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\EntryType;
use App\Models\AdmissionPrice;
use App\Models\CenterClosure;
use App\Models\LockedMonth;
use App\Models\StudentEntry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A monthly subscription is paid on a student's monthly visit to a center
 * and covers their monthly visits there for one month from that day.
 */
class MonthlySubscription
{
    public const CHARGED = 'charged';

    public const COVERED = 'covered';

    /**
     * Re-derive charged/covered for all monthly visits of a student in one
     * center, e.g. after a visit was added, moved or deleted. A subscription
     * starts on the visit that pays it and runs to the same date next month,
     * that day included (Nov 15 → Dec 15);
     * the next visit after that pays a new one. Days the center is closed in
     * that month lengthen it by as many days. Visits recorded before
     * subscriptions were tracked (status NULL) are left as they are, but
     * still open a period, since their payment date is unknown.
     */
    public static function refresh(string $studentId, int $centerId): void
    {
        $rows = DB::table('student_entries')
            ->where('student_id', $studentId)
            ->where('center_id', $centerId)
            ->where('entry_type', EntryType::Monthly())
            ->orderBy('entry_time')
            ->orderBy('id')
            ->get(['id', 'entry_time', 'monthly_status', 'monthly_admission_fee']);

        if ($rows->isEmpty()) {
            return;
        }

        $registered = static::registeredPeriods($studentId, $centerId);
        $closures = CenterClosure::rangesFor($centerId);
        $coveredUntil = null;

        foreach ($rows as $row) {
            $day = Carbon::parse($row->entry_time)->startOfDay();

            // A registered subscription comes first: its visits are covered
            // by the amount registered with it and open no automatic period.
            if (static::isRegistered($registered, $day->toDateString())) {
                $pays = false;
            } else {
                $pays = $coveredUntil === null || $day->gt($coveredUntil);

                if ($pays) {
                    $coveredUntil = CenterClosure::extend($closures, $day, static::coveredUntil($day));
                }
            }

            // Untracked visits, and visits inside a locked month, keep what they have.
            if ($row->monthly_status === null || LockedMonth::isLocked($day)) {
                continue;
            }

            $values = $pays
                ? [
                    'monthly_status' => self::CHARGED,
                    'monthly_admission_fee' => AdmissionPrice::amountOn($centerId, EntryType::Monthly, $day->toDateString()),
                ]
                : ['monthly_status' => self::COVERED, 'monthly_admission_fee' => null];

            if ($row->monthly_status !== $values['monthly_status']
                || ($row->monthly_admission_fee === null ? null : (int) $row->monthly_admission_fee) !== $values['monthly_admission_fee']) {
                DB::table('student_entries')->where('id', $row->id)->update($values);
            }
        }
    }

    /** Re-derive the monthly visits of a student everywhere, after a registered subscription changed. */
    public static function refreshStudent(string $studentId): void
    {
        DB::table('student_entries')
            ->where('student_id', $studentId)
            ->where('entry_type', EntryType::Monthly())
            ->distinct()
            ->pluck('center_id')
            ->each(fn ($centerId) => static::refresh($studentId, (int) $centerId));
    }

    /**
     * Periods of the subscriptions registered for a student that are valid
     * in a center: those paid in any center of its city, each lengthened by
     * the days the center it was paid in was closed during it.
     *
     * @return list<array{0: string, 1: string}> [first day, last day]
     */
    public static function registeredPeriods(string $studentId, int $centerId): array
    {
        if (! Schema::hasTable('student_subscriptions')) {
            return [];
        }

        $cityId = DB::table('centers')->where('id', $centerId)->value('city_id');

        return DB::table('student_subscriptions')
            ->join('centers', 'centers.id', '=', 'student_subscriptions.center_id')
            ->where('student_subscriptions.student_id', $studentId)
            ->when(
                $cityId === null,
                fn ($query) => $query->where('centers.id', $centerId),
                fn ($query) => $query->where('centers.city_id', $cityId),
            )
            ->orderBy('student_subscriptions.starts_on')
            ->get(['student_subscriptions.center_id', 'student_subscriptions.starts_on', 'student_subscriptions.ends_on'])
            ->map(fn (object $period): array => [
                substr((string) $period->starts_on, 0, 10),
                static::lastDay((int) $period->center_id, Carbon::parse($period->starts_on), Carbon::parse($period->ends_on))->toDateString(),
            ])
            ->all();
    }

    /** @param  list<array{0: string, 1: string}>  $periods */
    protected static function isRegistered(array $periods, string $day): bool
    {
        foreach ($periods as [$from, $to]) {
            if ($day >= $from && $day <= $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * The last day a subscription paid in a center covers once the days the
     * center is closed during it are added.
     */
    public static function lastDay(int $centerId, Carbon $start, Carbon $end): Carbon
    {
        return CenterClosure::extend(CenterClosure::rangesFor($centerId), $start->copy()->startOfDay(), $end->copy()->startOfDay());
    }

    /** Last day covered by a subscription paid on $day: the same date next month. */
    public static function coveredUntil(Carbon $day): Carbon
    {
        return $day->copy()->addMonthNoOverflow();
    }

    /** Whether subscriptions can be registered yet (asked once per request: entry lists ask per row). */
    public static function hasRegistered(): bool
    {
        return once(fn (): bool => Schema::hasTable('student_subscriptions'));
    }

    /**
     * The registered subscription amount paid on the visit of the outer
     * student_entries query: its center and day are those the subscription
     * was paid in, and it is the student's first monthly visit that day.
     * Shown with the visit only; the income is the subscription's own.
     */
    public static function registeredPaymentQuery(): Builder
    {
        return DB::table('student_subscriptions')
            ->select('student_subscriptions.amount')
            ->whereColumn('student_subscriptions.student_id', 'student_entries.student_id')
            ->whereColumn('student_subscriptions.center_id', 'student_entries.center_id')
            ->whereRaw(DB::getTablePrefix().'student_subscriptions.starts_on = DATE('.DB::getTablePrefix().'student_entries.entry_time)')
            ->where('student_entries.entry_type', EntryType::Monthly())
            ->where(fn (Builder $query) => $query
                ->whereNull('student_entries.monthly_status')
                ->orWhere('student_entries.monthly_status', self::COVERED))
            ->whereNotExists(fn (Builder $query) => $query
                ->selectRaw('1')
                ->from('student_entries as earlier')
                ->whereColumn('earlier.student_id', 'student_entries.student_id')
                ->whereColumn('earlier.center_id', 'student_entries.center_id')
                ->whereColumn('earlier.entry_type', 'student_entries.entry_type')
                ->whereColumn('earlier.entry_time', '<', 'student_entries.entry_time')
                ->whereColumn('earlier.entry_time', '>=', 'student_subscriptions.starts_on'))
            ->limit(1);
    }

    /** Re-read the fee of the charged visits between two days after a price change. */
    public static function recalculateFees(?int $centerId, string $from, ?string $to): void
    {
        static::recalculateSubscriptions($centerId, $from, $to);

        $to = min($to ?? today()->toDateString(), today()->toDateString());

        if ($to < $from) {
            return;
        }

        $groups = DB::table('student_entries')
            ->where('entry_type', EntryType::Monthly())
            ->where('monthly_status', self::CHARGED)
            ->when($centerId !== null, fn ($query) => $query->where('center_id', $centerId))
            ->whereDate('entry_time', '>=', $from)
            ->whereDate('entry_time', '<=', $to)
            ->selectRaw('center_id, DATE(entry_time) as day')
            ->distinct()
            ->get();

        foreach ($groups as $group) {
            DB::table('student_entries')
                ->where('entry_type', EntryType::Monthly())
                ->where('monthly_status', self::CHARGED)
                ->where('center_id', $group->center_id)
                ->whereDate('entry_time', $group->day)
                ->update(['monthly_admission_fee' => AdmissionPrice::amountOn((int) $group->center_id, EntryType::Monthly, (string) $group->day)]);
        }
    }

    /**
     * Re-read the amount of the subscriptions registered to start between
     * two days after a price change, scheduled ones included. One left
     * without a price keeps the amount it was paid with.
     */
    protected static function recalculateSubscriptions(?int $centerId, string $from, ?string $to): void
    {
        if (! Schema::hasTable('student_subscriptions')) {
            return;
        }

        $groups = DB::table('student_subscriptions')
            ->when($centerId !== null, fn ($query) => $query->where('center_id', $centerId))
            ->whereDate('starts_on', '>=', $from)
            ->when($to !== null, fn ($query) => $query->whereDate('starts_on', '<=', $to))
            ->select('center_id', 'starts_on')
            ->distinct()
            ->get();

        foreach ($groups as $group) {
            $day = substr((string) $group->starts_on, 0, 10);
            $amount = AdmissionPrice::amountOn((int) $group->center_id, EntryType::Monthly, $day);

            if ($amount !== null) {
                DB::table('student_subscriptions')
                    ->where('center_id', $group->center_id)
                    ->whereDate('starts_on', $day)
                    ->update(['amount' => $amount]);
            }
        }
    }

    /** "Paid" / "Covered monthly subscription", or the plain type of an entry. */
    public static function typeLabel(StudentEntry $entry): string
    {
        return match (true) {
            (int) $entry->entry_type !== EntryType::Monthly() => __('general.entry-types.'.$entry->entry_type),
            $entry->monthly_status === self::CHARGED, $entry->registered_payment !== null => __('general.admission_categories.monthly_charged'),
            $entry->monthly_status === self::COVERED => __('general.admission_categories.monthly_covered'),
            default => __('general.entry-types.'.$entry->entry_type),
        };
    }

    /** Whether an entry is covered and is not the visit the subscription was paid on. */
    public static function isCovered(StudentEntry $entry): bool
    {
        return $entry->monthly_status === self::COVERED && $entry->registered_payment === null;
    }
}
