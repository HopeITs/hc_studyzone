<?php

namespace App\Enums;

use ArchTech\Enums\InvokableCases;
use ArchTech\Enums\Values;

enum EntryType: int
{
    use InvokableCases, Values;

    // Define enum cases with associated integer values
    case Free = 0;
    case Daily = 1;
    case Monthly = 2;
    case Course = 3;
    case Hall = 4;
    case Event = 5;
    case FGD = 6;
    // A daily visit at the reduced daily price, picked by the staff at entry.
    case DailyReduced = 7;

    // Return the default case
    public static function default(): self
    {
        return self::Daily;
    }

    /** Daily visits pay the price of their own category on the visit day. */
    public function isDaily(): bool
    {
        return $this === self::Daily || $this === self::DailyReduced;
    }

    /** @return list<int> */
    public static function dailyValues(): array
    {
        return [self::Daily->value, self::DailyReduced->value];
    }
}
