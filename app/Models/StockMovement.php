<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StockMovementType;
use App\Traits\ActivityLog;
use App\Traits\GuardsLockedMonth;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    use ActivityLog, GuardsLockedMonth, HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'type' => StockMovementType::class,
        'quantity' => 'integer',
        'pack_quantity' => 'integer',
        'units_per_pack' => 'integer',
        'cost' => 'integer',
    ];

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }
}
