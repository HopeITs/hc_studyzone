<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CashShiftStatus;
use App\Enums\InvoiceStatus;
use App\Support\MonthlySubscription;
use App\Traits\ActivityLog;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class CashShift extends Model
{
    use ActivityLog, HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'status' => CashShiftStatus::class,
        'is_backdated' => 'boolean',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
        'opening_cash' => 'integer',
        'cash_income' => 'integer',
        'expenses_total' => 'integer',
        'counted_cash' => 'integer',
        'original_counted_cash' => 'integer',
        'difference' => 'integer',
        'corrected_at' => 'datetime',
    ];

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The general admin who last corrected the counted cash, if any. */
    public function corrector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'shift_id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'shift_id');
    }

    /**
     * Everything the drawer took in while the shift was open: paid invoices,
     * the entry fees collected at the door, and the monthly subscriptions
     * registered — the last two live on their own rows, not on invoices.
     */
    protected function computedCashIncome(): Attribute
    {
        return Attribute::make(
            get: fn (): int => $this->computed_invoice_income
                + $this->computed_admission_fees
                + $this->computed_subscription_income,
        );
    }

    protected function computedInvoiceIncome(): Attribute
    {
        return Attribute::make(
            get: fn (): int => (int) $this->countedInvoices()->sum('total'),
        );
    }

    /**
     * The paid invoices whose money this shift counts — cancelled/unpaid money
     * never entered the drawer. The shift's totals and its details page both
     * read from here, so they always agree.
     *
     * Besides the shift's own invoices, it takes the paid entry invoices
     * (services added on the entry screens: internet, drawing room,
     * printing…) that were made while no shift was open, so they have no
     * shift: they count in the shift whose time covers them.
     *
     * @return Builder<Invoice>
     */
    public function countedInvoices(): Builder
    {
        [$from, $to, $fromInclusive] = $this->admissionWindow();

        return Invoice::query()
            ->where('status', InvoiceStatus::Paid->value)
            ->where(fn (Builder $query) => $query
                ->where('shift_id', $this->getKey())
                ->orWhere(fn (Builder $query) => $query
                    ->where('center_id', $this->center_id)
                    ->whereNull('shift_id')
                    ->whereNotNull('entry_id')
                    ->where('created_at', $fromInclusive ? '>=' : '>', $from)
                    ->where('created_at', '<=', $to)));
    }

    protected function computedSubscriptionIncome(): Attribute
    {
        return Attribute::make(
            get: fn (): int => Schema::hasTable('student_subscriptions')
                ? (int) $this->countedSubscriptions()->sum('amount')
                : 0,
        );
    }

    /**
     * Monthly subscriptions registered for the shift's center while it was
     * open. A subscription is paid on its start day, so one that started
     * before the shift's day is an old payment entered late: its money never
     * entered this drawer.
     *
     * @return Builder<StudentSubscription>
     */
    public function countedSubscriptions(): Builder
    {
        [$from, $to, $fromInclusive] = $this->admissionWindow();

        return StudentSubscription::query()
            ->where('center_id', $this->center_id)
            ->where('created_at', $fromInclusive ? '>=' : '>', $from)
            ->where('created_at', '<=', $to)
            ->whereDate('starts_on', '>=', $this->opened_at->toDateString());
    }

    /**
     * Entry fees of the shift's center during the shift: daily fees, and
     * monthly fees only where the visit charged the subscription (the same
     * rule the financial report uses). Covered and free visits carry none.
     */
    protected function computedAdmissionFees(): Attribute
    {
        return Attribute::make(
            get: function (): int {
                $row = $this->countedEntries()
                    ->toBase()
                    ->selectRaw(
                        'COALESCE(SUM(COALESCE(daily_admission_fee, 0)), 0) AS daily_fees,'
                        .' COALESCE(SUM(CASE WHEN monthly_status = ? THEN COALESCE(monthly_admission_fee, 0) ELSE 0 END), 0) AS monthly_fees',
                        [MonthlySubscription::CHARGED],
                    )
                    ->first();

                return (int) $row->daily_fees + (int) $row->monthly_fees;
            },
        );
    }

    /**
     * The visits of the shift's center during the shift, paying or not.
     *
     * @return Builder<StudentEntry>
     */
    public function countedEntries(): Builder
    {
        [$from, $to, $fromInclusive] = $this->admissionWindow();

        return StudentEntry::query()
            ->where('center_id', $this->center_id)
            ->where('entry_time', $fromInclusive ? '>=' : '>', $from)
            ->where('entry_time', '<=', $to);
    }

    /**
     * The time span whose entry fees, unlinked entry invoices and registered
     * subscriptions belong to this shift.
     *
     * It starts at the beginning of the shift's day, so visits taken before
     * the drawer was opened still count, unless an earlier shift of the
     * center closed that same day: then it starts right after that close.
     * It ends when the shift closed; while open, at the end of today (or of
     * its own day for a backdated shift).
     *
     * @return array{0: Carbon, 1: Carbon, 2: bool} [from, to, whether "from" itself is included]
     */
    public function admissionWindow(): array
    {
        $dayStart = $this->opened_at->copy()->startOfDay();

        $previousClose = static::query()
            ->where('center_id', $this->center_id)
            ->whereKeyNot($this->getKey())
            ->whereNotNull('closed_at')
            ->where('closed_at', '>=', $dayStart)
            ->where('closed_at', '<=', $this->opened_at)
            ->max('closed_at');

        $to = $this->closed_at?->copy()
            ?? ($this->is_backdated ? $this->opened_at->copy()->endOfDay() : now()->endOfDay());

        return $previousClose !== null
            ? [Carbon::parse($previousClose), $to, false]
            : [$dayStart, $to, true];
    }

    protected function computedExpenses(): Attribute
    {
        return Attribute::make(
            get: fn () => (int) $this->expenses()->sum('amount'),
        );
    }

    /** What should be in the drawer right now. */
    protected function expectedCash(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->opening_cash + $this->computed_cash_income - $this->computed_expenses,
        );
    }

    public function isOpen(): bool
    {
        return $this->status === CashShiftStatus::Open;
    }

    /**
     * The center's open shift for today's sales, if any. A backdated shift
     * is never returned here: today's sales, expenses and entry fees must
     * not land on a past day by accident.
     */
    public static function openShiftForCenter(int $centerId): ?self
    {
        return static::query()
            ->where('center_id', $centerId)
            ->where('status', CashShiftStatus::Open)
            ->where('is_backdated', false)
            ->latest('opened_at')
            ->first();
    }

    /** The center's open shift for entering a past day's sales, if any. */
    public static function openBackdatedShiftForCenter(int $centerId): ?self
    {
        return static::query()
            ->where('center_id', $centerId)
            ->where('status', CashShiftStatus::Open)
            ->where('is_backdated', true)
            ->latest('opened_at')
            ->first();
    }

    /**
     * Open a new shift for a center. Race-safe: the existing open shift (if any)
     * is locked, so two cashiers cannot both open one for the same center.
     *
     * With a past $day the shift is backdated: it records that day's sales
     * after the fact and lives beside today's shift, one of each per center.
     * Today (or no day) opens an ordinary shift.
     *
     * @throws ValidationException when the center already has an open shift of
     *                             that kind, the day is in the future, or its month is locked.
     */
    public static function open(int $centerId, int $userId, int $openingCash, CarbonInterface|string|null $day = null): self
    {
        $day = $day === null ? null : Carbon::parse($day)->startOfDay();

        if ($day !== null && $day->isFuture()) {
            throw ValidationException::withMessages([
                'shift' => __('finance.validation.shift_day_in_future'),
            ]);
        }

        $backdated = $day !== null && $day->lt(today());
        $openedAt = $backdated ? $day->copy()->setTimeFrom(now()) : now();

        if (LockedMonth::isLocked(now()) || LockedMonth::isLocked($openedAt)) {
            throw ValidationException::withMessages([
                'shift' => __('finance.validation.month_locked'),
            ]);
        }

        return DB::transaction(function () use ($centerId, $userId, $openingCash, $backdated, $openedAt): self {
            $alreadyOpen = static::query()
                ->where('center_id', $centerId)
                ->where('status', CashShiftStatus::Open)
                ->where('is_backdated', $backdated)
                ->lockForUpdate()
                ->exists();

            if ($alreadyOpen) {
                throw ValidationException::withMessages([
                    'shift' => __($backdated
                        ? 'finance.messages.center_has_open_backdated_shift'
                        : 'finance.messages.center_has_open_shift'),
                ]);
            }

            return static::create([
                'center_id' => $centerId,
                'user_id' => $userId,
                'opened_at' => $openedAt,
                'opening_cash' => $openingCash,
                'status' => CashShiftStatus::Open,
                'is_backdated' => $backdated,
            ]);
        });
    }

    /**
     * The time to record on anything this shift takes in right now. An
     * ordinary shift uses the real time; a backdated one keeps its own day
     * with the current time of day, never earlier than the shift's opening.
     */
    public function stamp(): Carbon
    {
        if (! $this->is_backdated) {
            return now();
        }

        $at = $this->opened_at->copy()->setTimeFrom(now());

        return $at->lt($this->opened_at) ? $this->opened_at->copy() : $at;
    }

    /**
     * Why this shift cannot be deleted, or null when it can. Only an open
     * shift with nothing attached may go: no invoice of any status and no
     * expense (the only records that point at a shift). A closed shift is
     * a fixed record of the drawer and is kept.
     */
    public function deletionBlocker(): ?string
    {
        if (! $this->isOpen()) {
            return __('finance.validation.shift_delete_closed');
        }

        if (LockedMonth::isLocked($this->opened_at)) {
            return __('finance.validation.month_locked');
        }

        $invoices = $this->invoices()->count();
        if ($invoices > 0) {
            return __('finance.validation.shift_delete_has_invoices', ['count' => $invoices]);
        }

        $expenses = $this->expenses()->count();
        if ($expenses > 0) {
            return __('finance.validation.shift_delete_has_expenses', ['count' => $expenses]);
        }

        return null;
    }

    /**
     * Delete an empty shift (see deletionBlocker). The row is locked and
     * checked again inside the transaction, so nothing slips in between.
     * The activity log records the deletion through the ActivityLog trait.
     *
     * @throws ValidationException when the shift is not empty, closed, or in a locked month.
     */
    public function deleteIfEmpty(): void
    {
        DB::transaction(function (): void {
            /** @var self $shift */
            $shift = static::query()->lockForUpdate()->findOrFail($this->id);

            $blocker = $shift->deletionBlocker();
            if ($blocker !== null) {
                throw ValidationException::withMessages(['shift' => $blocker]);
            }

            $shift->delete();
        });

        $this->exists = false;
    }

    /**
     * Close the shift: snapshot the computed income/expenses, record the
     * counted cash and the difference against the expected drawer amount.
     * A closed shift is immutable; a non-zero difference requires a note.
     *
     * @throws ValidationException when already closed, or on an unexplained difference.
     */
    public function close(int $countedCash, ?string $note = null): void
    {
        if (LockedMonth::isLocked(now()) || LockedMonth::isLocked($this->opened_at)) {
            throw ValidationException::withMessages([
                'shift' => __('finance.validation.month_locked'),
            ]);
        }

        DB::transaction(function () use ($countedCash, $note): void {
            /** @var self $shift Fresh, locked row so two users cannot close twice. */
            $shift = static::query()->lockForUpdate()->findOrFail($this->id);

            if (! $shift->isOpen()) {
                throw ValidationException::withMessages([
                    'shift' => __('finance.messages.shift_already_closed'),
                ]);
            }

            // Fix the closing time first, so the entry fees counted stop at
            // the close and later visits go to the next shift.
            $shift->closed_at = $shift->stamp();

            $cashIncome = $shift->computed_cash_income;
            $expensesTotal = $shift->computed_expenses;
            $expectedCash = $shift->opening_cash + $cashIncome - $expensesTotal;
            $difference = $countedCash - $expectedCash;

            if ($difference !== 0 && ($note === null || trim($note) === '')) {
                throw ValidationException::withMessages([
                    'closing_note' => __('finance.validation.note_required_on_difference'),
                ]);
            }

            $shift->forceFill([
                'cash_income' => $cashIncome,
                'expenses_total' => $expensesTotal,
                'counted_cash' => $countedCash,
                'difference' => $difference,
                'closing_note' => $note,
                'closed_at' => $shift->closed_at,
                'status' => CashShiftStatus::Closed,
            ])->save();

            // Keep the in-memory instance in sync with what was persisted.
            $this->setRawAttributes($shift->getAttributes(), true);
        });
    }

    /**
     * Correct the counted cash of a closed shift (a number typed wrong, e.g.
     * in the old pound). Income and expenses stay as they were snapshotted at
     * the close; only the counted cash and the difference change.
     *
     * The first number ever typed is kept in original_counted_cash, so a
     * second correction never loses it; the reason is required.
     *
     * @throws ValidationException when the shift is open, its month is locked, or no reason is given.
     */
    public function correctCountedCash(int $countedCash, string $reason, int $correctedBy): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'correction_note' => __('finance.validation.correction_reason_required'),
            ]);
        }

        if ($countedCash < 0) {
            throw ValidationException::withMessages([
                'counted_cash' => __('finance.validation.counted_cash_negative'),
            ]);
        }

        DB::transaction(function () use ($countedCash, $reason, $correctedBy): void {
            /** @var self $shift Fresh, locked row so two corrections cannot cross. */
            $shift = static::query()->lockForUpdate()->findOrFail($this->id);

            if ($shift->isOpen()) {
                throw ValidationException::withMessages([
                    'shift' => __('finance.validation.correct_open_shift'),
                ]);
            }

            if (LockedMonth::isLocked($shift->opened_at) || LockedMonth::isLocked($shift->closed_at)) {
                throw ValidationException::withMessages([
                    'shift' => __('finance.validation.month_locked'),
                ]);
            }

            $expectedCash = (int) $shift->opening_cash + (int) $shift->cash_income - (int) $shift->expenses_total;

            $shift->forceFill([
                'original_counted_cash' => $shift->original_counted_cash ?? $shift->counted_cash,
                'counted_cash' => $countedCash,
                'difference' => $countedCash - $expectedCash,
                'correction_note' => trim($reason),
                'corrected_by' => $correctedBy,
                'corrected_at' => now(),
            ])->save();

            $this->setRawAttributes($shift->getAttributes(), true);
        });
    }

    public function wasCorrected(): bool
    {
        return $this->corrected_at !== null;
    }
}
