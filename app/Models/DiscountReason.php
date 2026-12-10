<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\ActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A reason a reduced daily entry pays the reduced price, kept by the
 * general admin. A reason already given to entries is not deleted, only
 * stopped (is_active false), so the old entries keep it.
 */
class DiscountReason extends Model
{
    use ActivityLog;

    protected $fillable = ['name', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function entries(): HasMany
    {
        return $this->hasMany(StudentEntry::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * The reasons the staff may pick: the active ones, plus the one an
     * entry already has.
     *
     * @return array<int, string>
     */
    public static function options(?int $current = null): array
    {
        return static::query()
            ->where(fn (Builder $query) => $query->where('is_active', true)
                ->when($current !== null, fn (Builder $query) => $query->orWhere('id', $current)))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}
