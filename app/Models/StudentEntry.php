<?php

namespace App\Models;

use App\Enums\EntryType;
use App\Enums\InvoiceStatus;
use App\Support\MonthlySubscription;
use App\Traits\ActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;


class StudentEntry extends Model
{
    use HasUuids ,HasFactory,ActivityLog;

    public $incrementing = false; // Disable auto-increment
    protected $keyType = 'string'; // UUIDs are stored as strings
    protected $casts = [
        'entry_time' => 'datetime',
    ];
    protected $guarded = ['daily_admission_fee', 'monthly_status', 'monthly_admission_fee'];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    /** Who recorded the visit. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function discountReason(): BelongsTo
    {
        return $this->belongsTo(DiscountReason::class);
    }

    /**
     * Why a reduced daily or free entry is reduced or free: its reason, or
     * «other: note». Free entries recorded before the reasons have none.
     */
    public function discountReasonLabel(): ?string
    {
        if (DiscountReason::kindFor($this->entry_type) === null) {
            return null;
        }

        if ($this->discountReason !== null) {
            return $this->discountReason->name;
        }

        return $this->discount_note === null
            ? null
            : __('general.discount_reasons.other_with_note', ['note' => $this->discount_note]);
    }

    protected static function booted(): void
    {
        static::updating(function (StudentEntry $entry): void {
            if (($entry->isDirty('center_id') || $entry->isDirty('student_id')
                || ($entry->isDirty('entry_time') && $entry->getOriginal('entry_time')->toDateString() !== $entry->entry_time->toDateString()))
                && $entry->purchasedLines()->whereHas('invoice', fn ($query) => $query->where('status', InvoiceStatus::Paid->value))->exists()) {
                throw ValidationException::withMessages(['entry' => __('pos.errors.entry_has_sales')]);
            }
        });

        // The entry invoice must not outlive its entry: once the entry (and,
        // by cascade, its services) is gone, its money must leave the reports.
        static::deleting(function (StudentEntry $entry): void {
            if ($entry->purchasedLines()->whereHas('invoice', fn ($query) => $query->where('status', InvoiceStatus::Paid->value))->exists()) {
                throw ValidationException::withMessages(['entry' => __('pos.errors.entry_has_sales')]);
            }

            $entry->invoices()
                ->where('status', '!=', InvoiceStatus::Cancelled->value)
                ->get()
                ->each(function (Invoice $invoice): void {
                    $invoice->status = InvoiceStatus::Cancelled;
                    $invoice->save();
                });
        });
    }

    public function delete(): ?bool
    {
        return DB::transaction(fn () => parent::delete(), 3);
    }

    public function purchasedLines(): HasMany
    {
        return $this->hasMany(InvoiceItem::class, 'visit_id');
    }

    /** The student's entry today at a center (latest, if several). */
    public static function todayFor(string $studentId, int $centerId, bool $lock = false): ?self
    {
        return static::onDayFor($studentId, $centerId, today(), $lock);
    }

    /** The student's entry at this center on the given day, if any. */
    public static function onDayFor(string $studentId, int $centerId, \DateTimeInterface|string $day, bool $lock = false): ?self
    {
        return static::query()
            ->where('student_id', $studentId)
            ->where('center_id', $centerId)
            ->whereDate('entry_time', $day)
            ->latest('entry_time')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    /** Invoices generated from this entry's services (see EntryInvoiceService). */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'entry_id');
    }

    public function services(): HasMany
    {
        return $this->hasMany(EntryService::class, 'entry_id');
    }

    /** Services plus the admission fee (daily fee, or a paid monthly subscription). */
    public function getTotalAmountAttribute(): int
    {
        return (int) $this->services->sum('total') + (int) $this->admission_fee;
    }

    /**
     * The amount of the registered subscription paid on this visit, if any.
     * For display: reports count it from the subscription itself.
     */
    public function getRegisteredPaymentAttribute(): ?int
    {
        if ((int) $this->entry_type !== EntryType::Monthly() || ! $this->entry_time || ! MonthlySubscription::hasRegistered()) {
            return null;
        }

        $day = $this->entry_time->toDateString();

        // The loaded relation rules out nearly every visit without a query.
        $starts = $this->student?->subscriptions->contains(
            fn (StudentSubscription $subscription): bool => $subscription->center_id === (int) $this->center_id
                && $subscription->starts_on->toDateString() === $day,
        );

        if (! $starts) {
            return null;
        }

        $amount = static::query()->toBase()
            ->where('student_entries.id', $this->getKey())
            ->selectSub(MonthlySubscription::registeredPaymentQuery(), 'amount')
            ->value('amount');

        return $amount === null ? null : (int) $amount;
    }

    public function getAdmissionFeeAttribute(): ?int
    {
        $fee = $this->attributes['daily_admission_fee'] ?? $this->attributes['monthly_admission_fee'] ?? $this->registered_payment;

        return $fee === null ? null : (int) $fee;
    }

 public function getServicesListAttribute(): string
{
    // Uses the loaded relation, so the entries table does not query per row.
    return $this->loadMissing('services.service')->services
        ->groupBy(fn ($item) => $item->service->reference_column_name)
        ->map(function ($group, $referenceColumnName) {
            return match ($referenceColumnName) {
                'use_printer'  => 'طباعة',
                'use_plotter'  => 'بلوتر',
                'use_mecrator'   => 'ميكراتور',
                'use_internet' => 'انترنت',
                'use_drawer' => 'مرسم',
                'reservation' => 'حجز',
                'stationary' => 'قرطاسية',

                default        => $group->first()->service->name,
            };
        })
        ->implode(', ') ?: '-';
}

}

