<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EntryType;
use App\Support\MonthlySubscription;
use App\Traits\ActivityLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A monthly subscription registered for a student: amount, start and end.
 * Its amount is income of the center it was paid in, on its start date, and
 * it covers the student's monthly visits in every center of that city for
 * the whole period (see MonthlySubscription::refresh()).
 */
class StudentSubscription extends Model
{
    use ActivityLog;

    protected $fillable = ['student_id', 'center_id', 'amount', 'starts_on', 'ends_on', 'user_id', 'notes'];

    protected $casts = [
        'starts_on' => 'date:Y-m-d',
        'ends_on' => 'date:Y-m-d',
        'amount' => 'integer',
        'center_id' => 'integer',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The last day it covers, with the days its center was closed during it added. */
    public function effectiveEndsOn(): Carbon
    {
        return MonthlySubscription::lastDay((int) $this->center_id, $this->starts_on, $this->ends_on);
    }

    /** The days added to it for its center being closed. */
    public function closureDays(): int
    {
        return (int) $this->ends_on->diffInDays($this->effectiveEndsOn());
    }

    /** scheduled | active | expired, relative to today. */
    public function status(): string
    {
        if ($this->starts_on->isAfter(today())) {
            return 'scheduled';
        }

        return $this->effectiveEndsOn()->isBefore(today()) ? 'expired' : 'active';
    }

    /** Its income sits in the month it starts in; a locked month keeps its numbers. */
    public function isLocked(): bool
    {
        return LockedMonth::isLocked($this->starts_on);
    }

    protected static function booted(): void
    {
        static::saving(function (StudentSubscription $subscription): void {
            $subscription->assertValid();
        });

        static::saved(function (StudentSubscription $subscription): void {
            MonthlySubscription::refreshStudent((string) $subscription->student_id);

            $previous = $subscription->getOriginal('student_id');

            if ($previous && $previous !== $subscription->student_id) {
                MonthlySubscription::refreshStudent((string) $previous);
            }
        });

        static::deleting(function (StudentSubscription $subscription): void {
            if ($subscription->isLocked()) {
                static::fail('starts_on', 'month_locked', ['month' => $subscription->starts_on->translatedFormat('F Y')]);
            }
        });

        // The visits it covered go back to the automatic subscription rule.
        static::deleted(function (StudentSubscription $subscription): void {
            MonthlySubscription::refreshStudent((string) $subscription->student_id);
        });
    }

    public function save(array $options = []): bool
    {
        return DB::transaction(fn (): bool => parent::save($options), 3);
    }

    public function delete(): ?bool
    {
        return DB::transaction(fn (): ?bool => parent::delete(), 3);
    }

    /** @throws ValidationException */
    protected function assertValid(): void
    {
        if ($this->ends_on->lt($this->starts_on)) {
            static::fail('ends_on', 'end_before_start');
        }

        $original = $this->exists ? $this->getOriginal('starts_on') : null;

        foreach (array_filter([$this->starts_on, $original]) as $date) {
            if (LockedMonth::isLocked($date)) {
                static::fail('starts_on', 'month_locked', ['month' => $date->translatedFormat('F Y')]);
            }
        }

        // Only a center that has a monthly subscription price may take one.
        if (! $this->exists || $this->isDirty(['center_id', 'starts_on'])) {
            static::approvedAmount((int) $this->center_id, $this->starts_on->toDateString());
        }

        // One student's subscriptions are checked one at a time.
        Student::query()->whereKey($this->student_id)->lockForUpdate()->first();

        $cityId = Center::query()->whereKey($this->center_id)->value('city_id');

        $overlapping = static::query()
            ->where('student_id', $this->student_id)
            ->when($this->exists, fn ($query) => $query->whereKeyNot($this->getKey()))
            ->whereHas('center', fn ($query) => $cityId === null
                ? $query->whereKey($this->center_id)
                : $query->where('city_id', $cityId))
            ->whereDate('starts_on', '<=', $this->ends_on->toDateString())
            ->whereDate('ends_on', '>=', $this->starts_on->toDateString())
            ->orderBy('starts_on')
            ->first();

        if ($overlapping !== null) {
            static::fail('starts_on', 'overlap', [
                'from' => $overlapping->starts_on->toDateString(),
                'to' => $overlapping->ends_on->toDateString(),
            ]);
        }
    }

    /**
     * The monthly subscription price set for a center in the admission
     * categories on a day; a center without one takes no subscription.
     *
     * @throws ValidationException
     */
    public static function approvedAmount(int $centerId, string $date): int
    {
        return AdmissionPrice::amountOn($centerId, EntryType::Monthly, $date)
            ?? static::fail('center_id', 'no_monthly_price', ['date' => $date]);
    }

    /** @throws ValidationException */
    protected static function fail(string $field, string $key, array $replace = []): never
    {
        throw ValidationException::withMessages([
            $field => __('general.subscriptions.errors.'.$key, $replace),
        ]);
    }
}
