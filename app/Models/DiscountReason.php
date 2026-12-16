<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EntryType;
use App\Traits\ActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A reason an entry is reduced (reduced daily) or free, kept by the
 * general admin, with a short note on when to pick it. A reason already
 * given to entries is not deleted, only stopped (is_active false), so the
 * old entries keep it.
 */
class DiscountReason extends Model
{
    use ActivityLog;

    public const KIND_REDUCED = 'reduced';

    public const KIND_FREE = 'free';

    public const KINDS = [self::KIND_REDUCED, self::KIND_FREE];

    protected $fillable = ['kind', 'name', 'description', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function entries(): HasMany
    {
        return $this->hasMany(StudentEntry::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** The kind of reason an entry type gives, if it gives one. */
    public static function kindFor(mixed $entryType): ?string
    {
        return match (EntryType::tryFrom((int) $entryType)) {
            EntryType::DailyReduced => self::KIND_REDUCED,
            EntryType::Free => self::KIND_FREE,
            default => null,
        };
    }

    /**
     * The reasons of a kind the staff may pick: the active ones, plus the
     * one an entry already has.
     *
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function choices(string $kind, ?int $current = null): \Illuminate\Support\Collection
    {
        return static::query()
            ->where('kind', $kind)
            ->where(fn (Builder $query) => $query->where('is_active', true)
                ->when($current !== null, fn (Builder $query) => $query->orWhere('id', $current)))
            ->orderBy('id')
            ->get();
    }

    /** @return array<int, string> */
    public static function options(string $kind, ?int $current = null): array
    {
        return static::choices($kind, $current)->pluck('name', 'id')->all();
    }
}
