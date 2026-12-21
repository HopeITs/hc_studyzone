<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServicePrice extends Model
{
    protected $table = 'service_prices';

    /** Hides active prices other than the one in force today; the price history screen removes it. */
    public const IN_FORCE = 'in_force';

    protected $guarded = ['id'];

    protected $casts = [

        'is_active' => 'boolean',
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
    ];

    /**
     * A price may be entered ahead of its day: it stays active next to the
     * running one until then. Every read sees only the price in force, i.e.
     * the active price that started last. A price whose day has not come is
     * still used when the center has no other, so no service loses its price.
     */
    protected static function booted(): void
    {
        static::addGlobalScope(self::IN_FORCE, function (Builder $query): void {
            $query->where(fn (Builder $query) => $query
                ->where('service_prices.is_active', false)
                ->orWhereNotExists(fn ($newer) => $newer
                    ->from('service_prices as newer')
                    ->whereColumn('newer.service_id', 'service_prices.service_id')
                    ->whereColumn('newer.center_id', 'service_prices.center_id')
                    ->where('newer.is_active', true)
                    ->whereDate('newer.start_date', '<=', today())
                    ->where(fn ($newer) => $newer
                        ->whereDate('service_prices.start_date', '>', today())
                        ->orWhereColumn('newer.start_date', '>', 'service_prices.start_date'))));
        });
    }

    /** inactive | scheduled | active | expired, relative to today. */
    public function status(): string
    {
        if (! $this->is_active) {
            return 'inactive';
        }

        if ($this->start_date?->isAfter(today())) {
            return 'scheduled';
        }

        return static::query()->whereKey($this->getKey())->exists() ? 'active' : 'expired';
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    /**
     * Active price of each service in a center, keyed by service_id.
     * Services without an active price are omitted so callers can detect them.
     *
     * @param  array<int|string>  $serviceIds
     * @return array<int, int>
     */
    public static function activePricesFor(int $centerId, array $serviceIds): array
    {
        if (empty($serviceIds)) {
            return [];
        }

        return static::query()
            ->where('center_id', $centerId)
            ->where('is_active', true)
            ->whereNotNull('price')
            ->whereIn('service_id', $serviceIds)
            ->pluck('price', 'service_id')
            ->map(fn ($price) => (int) $price)
            ->all();
    }

    public function isValid()
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->start_date->isFuture()) {
            return false;
        }

        if ($this->end_date && $this->end_date->isPast()) {
            return false;
        }
    }
}
