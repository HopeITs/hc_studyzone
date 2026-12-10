<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EntryType;
use App\Support\MonthlySubscription;
use App\Traits\ActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Price history of the admission categories (daily entry, reduced daily
 * entry, monthly subscription). Rows of one category and one scope never overlap:
 * center_id NULL is the default price for every center, a center_id row
 * overrides the default in that center for its own period.
 */
class AdmissionPrice extends Model
{
    use ActivityLog;

    /** Admission categories that carry a price. */
    public const TYPES = [EntryType::Daily, EntryType::DailyReduced, EntryType::Monthly];

    protected $fillable = ['center_id', 'entry_type', 'amount', 'starts_on', 'ends_on'];

    protected $casts = [
        'starts_on' => 'date:Y-m-d',
        'ends_on' => 'date:Y-m-d',
        'amount' => 'integer',
        'entry_type' => 'integer',
        'center_id' => 'integer',
    ];

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function isDefault(): bool
    {
        return $this->center_id === null;
    }

    /** scheduled | active | expired, relative to today. */
    public function status(): string
    {
        if ($this->starts_on->isAfter(today())) {
            return 'scheduled';
        }

        return $this->ends_on !== null && $this->ends_on->isBefore(today()) ? 'expired' : 'active';
    }

    public function scopeCovering(Builder $query, string $date): Builder
    {
        return $query->whereDate('starts_on', '<=', $date)
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $date));
    }

    public function scopeOfScope(Builder $query, ?int $centerId): Builder
    {
        return $centerId === null ? $query->whereNull('center_id') : $query->where('center_id', $centerId);
    }

    /** The price a center pays for a category on a day: its own price, else the default. */
    public static function amountOn(int $centerId, EntryType $type, string $date): ?int
    {
        $amount = static::query()
            ->where('entry_type', $type->value)
            ->where(fn (Builder $query) => $query->where('center_id', $centerId)->orWhereNull('center_id'))
            ->covering($date)
            ->orderByRaw('center_id IS NULL')
            ->orderByDesc('starts_on')
            ->value('amount');

        return $amount === null ? null : (int) $amount;
    }

    /**
     * The centers a category has a price in on a day: null when the default
     * price covers every center, else those with a price of their own.
     *
     * @return list<int>|null
     */
    public static function centerIdsOn(EntryType $type, string $date): ?array
    {
        $centerIds = static::query()
            ->where('entry_type', $type->value)
            ->covering($date)
            ->pluck('center_id');

        if ($centerIds->contains(null)) {
            return null;
        }

        return $centerIds->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    /**
     * The entry types offered in the entry forms: the reduced daily entry
     * only in a center that has a reduced daily price on that day (or when
     * the entry already has it).
     *
     * @return array<int, string>
     */
    public static function entryTypeOptions(mixed $centerId, mixed $date, mixed $current = null): array
    {
        $options = __('general.entry-types');
        $reduced = EntryType::DailyReduced->value;
        $day = $date ? Carbon::parse($date)->toDateString() : today()->toDateString();

        $offered = (int) $current === $reduced
            || ($centerId && static::amountOn((int) $centerId, EntryType::DailyReduced, $day) !== null);

        return $offered ? $options : array_diff_key($options, [$reduced => true]);
    }

    /** The fee a daily visit (regular or reduced) pays in a center on a day. */
    public static function dailyFeeOn(int $centerId, string $date, EntryType $type = EntryType::Daily): ?int
    {
        return static::amountOn($centerId, $type, $date);
    }

    /**
     * Add a price to the history of a category, for every center
     * ($centerId null) or one center. The start may be in the past: the
     * price that was running then is closed the day before, and the daily
     * fee of the entries already recorded in the new period is recalculated.
     *
     * @throws ValidationException
     */
    public static function schedule(?int $centerId, EntryType $type, int $amount, string $start, ?string $end = null): self
    {
        abort_unless(in_array($type, self::TYPES, true), 422);

        $start = Carbon::parse($start)->toDateString();
        $end = $end ? Carbon::parse($end)->toDateString() : null;

        if ($end !== null && $end < $start) {
            static::fail('ends_on', 'end_before_start');
        }

        return DB::transaction(function () use ($centerId, $type, $amount, $start, $end): self {
            if ($centerId !== null) {
                Center::query()->lockForUpdate()->findOrFail($centerId);
            }

            /** @var Collection<int, self> $rows */
            $rows = static::query()
                ->where('entry_type', $type->value)
                ->ofScope($centerId)
                ->orderBy('starts_on')
                ->lockForUpdate()
                ->get();

            if ($rows->contains(fn (self $row) => $row->starts_on->toDateString() === $start)) {
                static::fail('starts_on', 'same_start');
            }

            $previous = $rows->last(fn (self $row) => $row->starts_on->toDateString() < $start);
            $next = $rows->first(fn (self $row) => $row->starts_on->toDateString() > $start);
            $nextStart = $next?->starts_on->toDateString();

            if ($next !== null) {
                $lastFree = Carbon::parse($nextStart)->subDay()->toDateString();

                if ($end !== null && $end > $lastFree) {
                    static::fail('ends_on', 'overlap_next', ['date' => $nextStart]);
                }

                $end ??= $lastFree;
            }

            if ($previous !== null && ($previous->ends_on === null || $previous->ends_on->toDateString() >= $start)) {
                // Only a period that simply ran until the next change may be
                // shortened; a price given its own end date is left intact.
                $runsUntilNext = $previous->ends_on === null
                    || ($nextStart !== null && $previous->ends_on->copy()->addDay()->toDateString() === $nextStart);

                if (! $runsUntilNext) {
                    static::fail('starts_on', 'overlap_previous', ['date' => $previous->ends_on->toDateString()]);
                }
            }

            static::assertMonthsOpen($start, $end);

            if ($previous !== null && ($previous->ends_on === null || $previous->ends_on->toDateString() >= $start)) {
                $previous->update(['ends_on' => Carbon::parse($start)->subDay()->toDateString()]);
            }

            $price = static::query()->create([
                'center_id' => $centerId,
                'entry_type' => $type->value,
                'amount' => $amount,
                'starts_on' => $start,
                'ends_on' => $end,
            ]);

            static::recalculate($type, $centerId, $start, $end);

            return $price;
        }, 3);
    }

    /**
     * The same price for several centers at once (null = the default for all
     * centers). All or nothing: if one center cannot take it, none is saved
     * and the error names that center.
     *
     * @param  array<int, int|null>  $centerIds
     *
     * @throws ValidationException
     */
    public static function scheduleFor(array $centerIds, EntryType $type, int $amount, string $start, ?string $end = null): self
    {
        $centerIds = array_values(array_unique($centerIds, SORT_REGULAR));

        if ($centerIds === []) {
            static::fail('center_ids', 'no_center');
        }

        return DB::transaction(function () use ($centerIds, $type, $amount, $start, $end): self {
            $price = null;

            foreach ($centerIds as $centerId) {
                try {
                    $price = static::schedule($centerId, $type, $amount, $start, $end);
                } catch (ValidationException $exception) {
                    if ($centerId === null || count($centerIds) === 1) {
                        throw $exception;
                    }

                    $center = Center::query()->find($centerId)?->name ?? (string) $centerId;

                    throw ValidationException::withMessages([
                        'center_ids' => $center.': '.collect($exception->errors())->flatten()->first(),
                    ]);
                }
            }

            return $price;
        });
    }

    /**
     * Fix a price entered by mistake: its amount and/or end date. The start
     * stays (a wrong start is fixed by deleting the price and adding it
     * again). The old values stay in the activity log, and the fees of the
     * entries in the affected period are recalculated.
     *
     * @throws ValidationException
     */
    public function correct(int $amount, ?string $end): void
    {
        DB::transaction(function () use ($amount, $end): void {
            $row = static::query()->lockForUpdate()->findOrFail($this->getKey());
            $start = $row->starts_on->toDateString();
            $oldEnd = $row->ends_on?->toDateString();
            $end = $end ? Carbon::parse($end)->toDateString() : null;

            if ($end !== null && $end < $start) {
                static::fail('ends_on', 'end_before_start');
            }

            $next = $row->neighbour('>');

            if ($next !== null) {
                $nextStart = $next->starts_on->toDateString();

                if ($end === null || $end >= $nextStart) {
                    static::fail('ends_on', 'overlap_next', ['date' => $nextStart]);
                }
            }

            // The whole period the old or the new values covered.
            $until = ($oldEnd === null || $end === null) ? null : max($oldEnd, $end);
            static::assertMonthsOpen($start, $until);

            $row->update(['amount' => $amount, 'ends_on' => $end]);
            static::recalculate(EntryType::from($row->entry_type), $row->center_id, $start, $until);
        });
    }

    /**
     * Delete a price entered by mistake (active, past or scheduled). The
     * price before it runs on again up to the next one, and the fees of the
     * entries in its period are recalculated.
     *
     * @throws ValidationException
     */
    public function remove(): void
    {
        DB::transaction(function (): void {
            $row = static::query()->lockForUpdate()->findOrFail($this->getKey());
            $start = $row->starts_on->toDateString();
            $end = $row->ends_on?->toDateString();

            static::assertMonthsOpen($start, $end);

            $previous = $row->neighbour('<');
            $next = $row->neighbour('>');

            $row->delete();

            // Only a period that ran until this price is extended again; a
            // price given its own end date keeps it.
            if ($previous !== null && $previous->ends_on?->copy()->addDay()->toDateString() === $start) {
                $previous->update(['ends_on' => $next?->starts_on->copy()->subDay()->toDateString()]);
            }

            static::recalculate(EntryType::from($row->entry_type), $row->center_id, $start, $end);
        });
    }

    /** The price just before ('<') or after ('>') this one in its category and scope. */
    protected function neighbour(string $direction): ?self
    {
        return static::query()
            ->where('entry_type', $this->entry_type)
            ->ofScope($this->center_id)
            ->whereDate('starts_on', $direction, $this->starts_on->toDateString())
            ->orderBy('starts_on', $direction === '<' ? 'desc' : 'asc')
            ->lockForUpdate()
            ->first();
    }

    protected static function recalculate(EntryType $type, ?int $centerId, string $from, ?string $to): void
    {
        $type->isDaily()
            ? static::recalculateDailyFees($centerId, $from, $to, $type)
            : MonthlySubscription::recalculateFees($centerId, $from, $to);
    }

    /**
     * Re-read the daily fee of the daily entries of one category (regular
     * or reduced) recorded between two days, in one center or (for a
     * default price) in every center.
     */
    public static function recalculateDailyFees(?int $centerId, string $from, ?string $to, EntryType $type = EntryType::Daily): void
    {
        $to = min($to ?? today()->toDateString(), today()->toDateString());

        if ($to < $from) {
            return;
        }

        $groups = DB::table('student_entries')
            ->where('entry_type', $type->value)
            ->when($centerId !== null, fn ($query) => $query->where('center_id', $centerId))
            ->whereDate('entry_time', '>=', $from)
            ->whereDate('entry_time', '<=', $to)
            ->selectRaw('center_id, DATE(entry_time) as day')
            ->distinct()
            ->get();

        foreach ($groups as $group) {
            DB::table('student_entries')
                ->where('entry_type', $type->value)
                ->where('center_id', $group->center_id)
                ->whereDate('entry_time', $group->day)
                ->update(['daily_admission_fee' => static::dailyFeeOn((int) $group->center_id, (string) $group->day, $type)]);
        }
    }

    /** A locked month keeps its entries, so no price may reach into it. */
    protected static function assertMonthsOpen(string $start, ?string $end): void
    {
        $last = Carbon::parse(min($end ?? today()->toDateString(), today()->toDateString()))->startOfMonth();

        for ($month = Carbon::parse($start)->startOfMonth(); $month->lte($last); $month->addMonth()) {
            if (LockedMonth::isLocked($month)) {
                static::fail('starts_on', 'month_locked', ['month' => $month->translatedFormat('F Y')]);
            }
        }
    }

    /** @throws ValidationException */
    protected static function fail(string $field, string $key, array $replace = []): never
    {
        throw ValidationException::withMessages([
            $field => __('general.admission_categories.errors.'.$key, $replace),
        ]);
    }
}
