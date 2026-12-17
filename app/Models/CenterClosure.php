<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EntryType;
use App\Support\MonthlySubscription;
use App\Traits\ActivityLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Days one or more centers are closed. A monthly subscription running in a
 * closed center (registered, or paid on a visit) is lengthened by the
 * closed days that fall in it, so the students get the days back. Money
 * does not move: the amount stays on the day it was paid.
 */
class CenterClosure extends Model
{
    use ActivityLog;

    protected $fillable = ['reason', 'starts_on', 'ends_on', 'user_id'];

    protected $casts = [
        'starts_on' => 'date:Y-m-d',
        'ends_on' => 'date:Y-m-d',
    ];

    public function centers(): BelongsToMany
    {
        return $this->belongsToMany(Center::class, 'center_closure_center');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function days(): int
    {
        return (int) $this->starts_on->diffInDays($this->ends_on) + 1;
    }

    /**
     * Record a closure for one or more centers, and lengthen the monthly
     * subscriptions it falls in.
     *
     * @param  array{reason: string, starts_on: string, ends_on: string, center_ids: array<int, int|string>}  $data
     *
     * @throws ValidationException
     */
    public static function store(array $data): self
    {
        [$attributes, $centerIds] = static::attributesFrom($data);

        return DB::transaction(function () use ($attributes, $centerIds): self {
            $closure = static::query()->create($attributes + ['user_id' => auth()->id()]);
            $closure->centers()->sync($centerIds);
            static::refreshSubscriptions($centerIds, $attributes['starts_on']);

            return $closure;
        }, 3);
    }

    /**
     * @param  array{reason: string, starts_on: string, ends_on: string, center_ids: array<int, int|string>}  $data
     *
     * @throws ValidationException
     */
    public function change(array $data): void
    {
        [$attributes, $centerIds] = static::attributesFrom($data);

        DB::transaction(function () use ($attributes, $centerIds): void {
            $before = $this->centers()->pluck('centers.id')->map(fn ($id): int => (int) $id)->all();
            $from = min($attributes['starts_on'], $this->starts_on->toDateString());

            $this->update($attributes);
            $this->centers()->sync($centerIds);
            static::refreshSubscriptions(array_values(array_unique([...$before, ...$centerIds])), $from);
        }, 3);
    }

    /** Remove a closure: the subscriptions it lengthened end on their own day again. */
    public function remove(): void
    {
        DB::transaction(function (): void {
            $centerIds = $this->centers()->pluck('centers.id')->map(fn ($id): int => (int) $id)->all();
            $from = $this->starts_on->toDateString();

            $this->delete();
            static::refreshSubscriptions($centerIds, $from);
        }, 3);
    }

    /**
     * The closed days of a center, overlapping closures merged, in order.
     *
     * @return list<array{0: string, 1: string}> [first day, last day]
     */
    public static function rangesFor(int $centerId): array
    {
        if (! Schema::hasTable('center_closures')) {
            return [];
        }

        $merged = [];

        $rows = DB::table('center_closures')
            ->join('center_closure_center', 'center_closure_center.center_closure_id', '=', 'center_closures.id')
            ->where('center_closure_center.center_id', $centerId)
            ->orderBy('center_closures.starts_on')
            ->get(['center_closures.starts_on', 'center_closures.ends_on']);

        foreach ($rows as $row) {
            $from = substr((string) $row->starts_on, 0, 10);
            $to = substr((string) $row->ends_on, 0, 10);
            $last = count($merged) - 1;

            if ($last >= 0 && $from <= Carbon::parse($merged[$last][1])->addDay()->toDateString()) {
                $merged[$last][1] = max($merged[$last][1], $to);
            } else {
                $merged[] = [$from, $to];
            }
        }

        return $merged;
    }

    /**
     * The last day of a period from $start to $end once lengthened by the
     * closed days in it. The added days may run into another closure, which
     * lengthens it again.
     *
     * @param  list<array{0: string, 1: string}>  $ranges
     */
    public static function extend(array $ranges, Carbon $start, Carbon $end): Carbon
    {
        $added = 0;

        do {
            $previous = $added;
            $added = static::closedDays($ranges, $start, $end->copy()->addDays($previous));
        } while ($added !== $previous);

        return $end->copy()->addDays($added);
    }

    /** @param  list<array{0: string, 1: string}>  $ranges */
    public static function closedDays(array $ranges, Carbon $start, Carbon $end): int
    {
        $days = 0;
        $from = $start->toDateString();
        $to = $end->toDateString();

        foreach ($ranges as [$closedFrom, $closedTo]) {
            $first = max($from, $closedFrom);
            $last = min($to, $closedTo);

            if ($first <= $last) {
                $days += (int) Carbon::parse($first)->diffInDays(Carbon::parse($last)) + 1;
            }
        }

        return $days;
    }

    /**
     * Re-derive the monthly visits that a closure in these centers may reach,
     * on or after $from: the students' automatic periods there, and the
     * subscriptions registered in them. Visits in a locked month keep what
     * they have.
     *
     * @param  list<int>  $centerIds
     */
    public static function refreshSubscriptions(array $centerIds, string $from): void
    {
        if ($centerIds === []) {
            return;
        }

        // A period paid up to a month before the closure can reach it, and
        // an earlier closure may have lengthened it further.
        $since = Carbon::parse($from)->subMonthsNoOverflow(3)->toDateString();

        DB::table('student_entries')
            ->whereIn('center_id', $centerIds)
            ->where('entry_type', EntryType::Monthly())
            ->whereDate('entry_time', '>=', $since)
            ->select('student_id', 'center_id')
            ->distinct()
            ->get()
            ->each(fn (object $pair) => MonthlySubscription::refresh((string) $pair->student_id, (int) $pair->center_id));

        if (Schema::hasTable('student_subscriptions')) {
            DB::table('student_subscriptions')
                ->whereIn('center_id', $centerIds)
                ->whereDate('ends_on', '>=', $since)
                ->distinct()
                ->pluck('student_id')
                ->each(fn ($studentId) => MonthlySubscription::refreshStudent((string) $studentId));
        }
    }

    /**
     * @return array{0: array{reason: string, starts_on: string, ends_on: string}, 1: list<int>}
     *
     * @throws ValidationException
     */
    protected static function attributesFrom(array $data): array
    {
        $start = Carbon::parse($data['starts_on'])->toDateString();
        $end = Carbon::parse($data['ends_on'])->toDateString();
        $centerIds = array_values(array_unique(array_map(intval(...), (array) ($data['center_ids'] ?? []))));

        if ($end < $start) {
            throw ValidationException::withMessages(['ends_on' => __('general.center_closures.errors.end_before_start')]);
        }

        if ($centerIds === []) {
            throw ValidationException::withMessages(['center_ids' => __('general.center_closures.errors.no_center')]);
        }

        return [['reason' => trim((string) $data['reason']), 'starts_on' => $start, 'ends_on' => $end], $centerIds];
    }
}
