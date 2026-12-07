<?php

declare(strict_types=1);

namespace App\Enums;

use ArchTech\Enums\InvokableCases;
use ArchTech\Enums\Values;

enum InventoryUnit: string
{
    use InvokableCases, Values;

    case Piece = 'piece';
    case Box = 'box';
    case Carton = 'carton';
    case Pack = 'pack';
    case Bag = 'bag';
    case Bottle = 'bottle';
    case Sheet = 'sheet';
    case Kg = 'kg';
    case Gram = 'gram';
    case Ream = 'ream';
    case Meter = 'meter';
    case Liter = 'liter';

    public static function default(): self
    {
        return self::Piece;
    }

    public function label(): string
    {
        return __('inventory.units.'.$this->value);
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $unit) => [$unit->value => $unit->label()])
            ->all();
    }
}
