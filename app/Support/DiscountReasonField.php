<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\EntryType;
use App\Models\DiscountReason;
use App\Models\StudentEntry;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;

/**
 * The «discount reason» fields of the entry forms, shown for a reduced
 * daily entry only: a reason from the list, or «other» with a note.
 */
final class DiscountReasonField
{
    public const OTHER = 'other';

    /** @return array<int, Select|TextInput> */
    public static function components(?StudentEntry $entry = null): array
    {
        $isReduced = fn (callable $get): bool => (int) $get('entry_type') === EntryType::DailyReduced();

        return [
            Select::make('discount_reason')
                ->label(__('general.discount_reasons.field'))
                ->options(fn (): array => DiscountReason::options($entry?->discount_reason_id)
                    + [self::OTHER => __('general.discount_reasons.other')])
                ->visible($isReduced)
                ->required($isReduced)
                ->live()
                ->columnSpan(1),
            TextInput::make('discount_note')
                ->label(__('general.discount_reasons.note'))
                ->maxLength(255)
                ->visible(fn (callable $get): bool => $isReduced($get) && $get('discount_reason') === self::OTHER)
                ->required(fn (callable $get): bool => $isReduced($get) && $get('discount_reason') === self::OTHER)
                ->columnSpan(1),
        ];
    }

    /** @return array{discount_reason: int|string|null, discount_note: ?string} */
    public static function fill(StudentEntry $entry): array
    {
        $isReduced = (int) $entry->entry_type === EntryType::DailyReduced();

        return [
            'discount_reason' => $isReduced ? ($entry->discount_reason_id ?? self::OTHER) : null,
            'discount_note' => $entry->discount_note,
        ];
    }

    /** @return array{discount_reason_id: ?int, discount_note: ?string} */
    public static function attributes(array $data): array
    {
        $reason = $data['discount_reason'] ?? null;
        $isOther = $reason === self::OTHER;

        return [
            'discount_reason_id' => $reason === null || $isOther ? null : (int) $reason,
            'discount_note' => $isOther ? ($data['discount_note'] ?? null) : null,
        ];
    }
}
