<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\DiscountReason;
use App\Models\StudentEntry;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;

/**
 * The «reason» fields of the entry forms, shown for a reduced daily or a
 * free entry: a reason of that kind from the list (each with a short note
 * on when to pick it), or «other» with a note. A free entry recorded
 * before the free reasons may be saved again without one.
 */
final class DiscountReasonField
{
    public const OTHER = 'other';

    /** @return array<int, Radio|TextInput> */
    public static function components(?StudentEntry $entry = null): array
    {
        $kind = fn (callable $get): ?string => DiscountReason::kindFor($get('entry_type'));
        $current = $entry?->discount_reason_id;

        return [
            Radio::make('discount_reason')
                ->label(fn (callable $get): string => __('general.discount_reasons.field.'.($kind($get) ?? DiscountReason::KIND_REDUCED)))
                ->options(fn (callable $get): array => $kind($get) === null ? [] : DiscountReason::options($kind($get), $current)
                    + [self::OTHER => __('general.discount_reasons.other')])
                ->descriptions(fn (callable $get): array => $kind($get) === null ? [] : DiscountReason::choices($kind($get), $current)
                    ->mapWithKeys(fn (DiscountReason $reason): array => [$reason->id => (string) $reason->description])
                    ->all() + [self::OTHER => __('general.discount_reasons.other_help')])
                ->visible(fn (callable $get): bool => $kind($get) !== null)
                ->required(fn (callable $get): bool => static::isRequired($kind($get), $entry, $get('entry_type')))
                ->live()
                ->columnSpanFull(),
            TextInput::make('discount_note')
                ->label(__('general.discount_reasons.note'))
                ->maxLength(255)
                ->visible(fn (callable $get): bool => $kind($get) !== null && $get('discount_reason') === self::OTHER)
                ->required(fn (callable $get): bool => $kind($get) !== null && $get('discount_reason') === self::OTHER)
                ->columnSpan(2),
        ];
    }

    /**
     * A reason is required, except for a free entry recorded before the
     * free reasons that stays free.
     */
    protected static function isRequired(?string $kind, ?StudentEntry $entry, mixed $type): bool
    {
        if ($kind === null) {
            return false;
        }

        $oldFreeEntry = $kind === DiscountReason::KIND_FREE
            && $entry !== null
            && (int) $entry->getOriginal('entry_type') === (int) $type;

        return ! $oldFreeEntry;
    }

    /** @return array{discount_reason: int|string|null, discount_note: ?string} */
    public static function fill(StudentEntry $entry): array
    {
        $reason = match (true) {
            DiscountReason::kindFor($entry->entry_type) === null => null,
            $entry->discount_reason_id !== null => $entry->discount_reason_id,
            $entry->discount_note !== null => self::OTHER,
            default => null,
        };

        return [
            'discount_reason' => $reason,
            'discount_note' => $entry->discount_note,
        ];
    }

    /** @return array{discount_reason_id: ?int, discount_note: ?string} */
    public static function attributes(array $data): array
    {
        $reason = $data['discount_reason'] ?? null;
        $isOther = $reason === self::OTHER;

        return [
            'discount_reason_id' => $reason === null || $reason === '' || $isOther ? null : (int) $reason,
            'discount_note' => $isOther ? ($data['discount_note'] ?? null) : null,
        ];
    }
}
