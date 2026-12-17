<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CashShiftStatus;
use App\Enums\InvoiceStatus;
use App\Traits\ActivityLog;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
        'difference' => 'integer',
    ];

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'shift_id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'shift_id');
    }

    /** Paid invoices only — cancelled/unpaid money never entered the drawer. */
    protected function computedCashIncome(): Attribute
    {
        return Attribute::make(
            get: fn () => (int) $this->invoices()
                ->where('status', InvoiceStatus::Paid->value)
                ->sum('total'),
        );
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
                'closed_at' => $shift->stamp(),
                'status' => CashShiftStatus::Closed,
            ])->save();

            // Keep the in-memory instance in sync with what was persisted.
            $this->setRawAttributes($shift->getAttributes(), true);
        });
    }
}
