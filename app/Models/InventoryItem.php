<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InventoryCategory;
use App\Enums\InventoryUnit;
use App\Enums\StockMovementType;
use App\Traits\ActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryItem extends Model
{
    use ActivityLog, HasFactory;

    protected $guarded = ['id'];

    /**
     * A category is chosen from InventoryCategory, never typed: whatever path
     * writes an item (screen, Excel, old-sales import), a name outside the
     * list is refused. Items with no category yet may still be saved.
     */
    protected static function booted(): void
    {
        static::saving(function (self $item): void {
            if (! $item->isDirty('category') || $item->category === null) {
                return;
            }

            $category = InventoryCategory::fromName($item->category);

            if ($category === null) {
                throw ValidationException::withMessages([
                    'category' => __('inventory.validation.invalid_category', ['name' => $item->category]),
                ]);
            }

            // Store the exact name from the list (spacing or letter forms may differ).
            $item->category = $category->value;
        });
    }

    protected $casts = [
        'unit' => InventoryUnit::class,
        'purchase_unit' => InventoryUnit::class,
        'units_per_purchase' => 'integer',
        'purchase_cost' => 'integer',
        'sale_price' => 'integer',
        'min_stock_threshold' => 'integer',
        'last_purchase_date' => 'date:Y-m-d',
        'is_active' => 'boolean',
    ];

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The service that sells this item (e.g. white A4 paper), if it is not sold by itself. */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /** Active items a customer may buy: raw materials are for the center's own use. */
    public function scopeSellable(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(fn (Builder $query) => $query
                ->whereNull('category')
                ->orWhere('category', '!=', InventoryCategory::RawMaterials->value));
    }

    /**
     * The item each service is taken from in a center, keyed by service id.
     * Services with no linked item do not touch the stock.
     *
     * @param  array<int, int|string|null>  $serviceIds
     * @return array<int, int>
     */
    public static function idsForServices(int $centerId, array $serviceIds): array
    {
        return static::query()
            ->where('center_id', $centerId)
            ->where('is_active', true)
            ->whereIn('service_id', array_filter($serviceIds))
            ->pluck('id', 'service_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * The center's item that already carries this name (inactive ones included),
     * ignoring spacing, case and Arabic letter forms.
     */
    public static function findByName(int $centerId, string $name, ?int $exceptId = null): ?self
    {
        $key = InventoryCategory::normalize($name);

        return static::query()
            ->where('center_id', $centerId)
            ->when($exceptId !== null, fn (Builder $query) => $query->whereKeyNot($exceptId))
            ->get(['id', 'name', 'is_active'])
            ->first(fn (self $item): bool => InventoryCategory::normalize($item->name) === $key);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function invoiceItems(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    // Stock is never stored: it is always the sum of signed movements,
    // so the movement log stays the single source of truth.
    protected function currentStock(): Attribute
    {
        return Attribute::make(
            get: fn () => (int) $this->movements()->sum('quantity'),
        );
    }

    public function isBelowThreshold(): bool
    {
        return $this->current_stock <= $this->min_stock_threshold;
    }

    /**
     * True when the item is bought in a bigger unit than it is sold in
     * (a box of 30 sold by the piece).
     */
    public function hasPurchasePack(): bool
    {
        return $this->purchase_unit !== null
            && $this->purchase_unit !== $this->unit
            && $this->units_per_purchase > 1;
    }

    /**
     * Turn what the user typed on a purchase line into stock units.
     * This is the only place that converts packs to units, so the purchase
     * action and warehouse expenses always agree.
     *
     * @return array{quantity: int, pack_quantity: ?int, units_per_pack: ?int}
     *
     * @throws ValidationException on a count or pack size below 1.
     */
    public function purchaseLine(int $count, bool $byPack, ?int $unitsPerPack = null): array
    {
        if ($count < 1) {
            throw ValidationException::withMessages([
                'quantity' => __('finance.validation.invalid_quantity'),
            ]);
        }

        if (! $byPack) {
            return ['quantity' => $count, 'pack_quantity' => null, 'units_per_pack' => null];
        }

        $unitsPerPack ??= $this->units_per_purchase;

        if ($unitsPerPack < 1) {
            throw ValidationException::withMessages([
                'units_per_pack' => __('inventory.validation.invalid_units_per_pack'),
            ]);
        }

        return [
            'quantity' => $count * $unitsPerPack,
            'pack_quantity' => $count,
            'units_per_pack' => $unitsPerPack,
        ];
    }

    /**
     * "2 علبة + 5 قطعة" for a stock in units, or null when the item has no pack.
     */
    public function stockInPacks(int $stock): ?string
    {
        if (! $this->hasPurchasePack() || $stock < $this->units_per_purchase) {
            return null;
        }

        $packs = intdiv($stock, $this->units_per_purchase);
        $rest = $stock % $this->units_per_purchase;

        $text = $packs.' '.$this->purchase_unit->label();

        return $rest > 0 ? $text.' + '.$rest.' '.$this->unit->label() : $text;
    }

    public function recordPurchase(
        int $quantity,
        int $cost,
        ?string $supplier = null,
        ?string $note = null,
        ?int $userId = null,
        ?int $packQuantity = null,
        ?int $unitsPerPack = null,
    ): StockMovement {
        if (LockedMonth::isLocked(now())) {
            throw ValidationException::withMessages([
                'month' => __('finance.validation.month_locked'),
            ]);
        }

        return DB::transaction(function () use ($quantity, $cost, $supplier, $note, $userId, $packQuantity, $unitsPerPack) {
            $movement = $this->movements()->create([
                'center_id' => $this->center_id,
                'user_id' => $userId,
                'type' => StockMovementType::Purchase,
                'quantity' => $quantity,
                'pack_quantity' => $packQuantity,
                'units_per_pack' => $unitsPerPack,
                'cost' => $cost,
                'note' => $note,
            ]);

            $attributes = [
                'last_purchase_date' => today(),
                // Keep the unit cost of the latest purchase on the item.
                'purchase_cost' => (int) round($cost / max(1, $quantity)),
            ];

            if (is_string($supplier) && trim($supplier) !== '') {
                $attributes['supplier'] = $supplier;
            }

            $this->update($attributes);

            return $movement;
        });
    }

    public function recordCountAdjustment(
        int $countedQuantity,
        string $note,
        ?int $userId = null,
    ): ?StockMovement {
        if (LockedMonth::isLocked(now())) {
            throw ValidationException::withMessages([
                'month' => __('finance.validation.month_locked'),
            ]);
        }

        return DB::transaction(function () use ($countedQuantity, $note, $userId) {
            $difference = $countedQuantity - $this->current_stock;

            if ($difference === 0) {
                return null;
            }

            return $this->movements()->create([
                'center_id' => $this->center_id,
                'user_id' => $userId,
                'type' => StockMovementType::Adjustment,
                'quantity' => $difference,
                'note' => $note,
            ]);
        });
    }
}
