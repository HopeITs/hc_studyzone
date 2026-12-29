<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\InventoryCategory;

/**
 * Tells what one old Java POS line is, from its menu section and item name.
 * Each center named its own sections, so entry fees sit under «دخولية» in
 * one center and «دخوليات» in another; there, the same section also holds
 * services (internet, printing), which are sales and must not be lost.
 */
final class JavaSaleLine
{
    /** Every spelling of the entry section, as InventoryCategory::normalize() writes it. */
    private const ENTRY_SECTIONS = ['دخوليه', 'دخوليات', 'الدخوليه', 'الدخوليات', 'entries', 'entry'];

    /** Items that are an entry fee whatever section they were filed under. */
    private const ENTRY_NAME = '/^(يومي|يوميه|دخوليه|دخوليات)(?!\pL)/u';

    /** People, not services: «طالب قاعة» is an entry, «حجز قاعة» is a booking. */
    private const PERSON_NAME = '/^(طالب|مشترك)(?!\pL)/u';

    /** services.reference_column_name => the item names the centers used for it. */
    private const SERVICES = [
        'use_printer' => '/طباع|(?<!\pL)وجه|^a4/u',
        'use_internet' => '/انترن|(?<!\pL)(ال)?نت(?!\pL)/u',
        'use_drawer' => '/مرسم/u',
        'use_mecrator' => '/مي?كرا?تور/u',
        'reservation' => '/قاعه/u',
    ];

    /**
     * Whether the import leaves this line out, given the chosen sections.
     *
     * @param  array<array-key, string>  $excludedSections
     */
    public static function isExcluded(?string $section, string $name, array $excludedSections): bool
    {
        $section = InventoryCategory::normalize($section);
        $excluded = array_map(InventoryCategory::normalize(...), array_values($excludedSections));

        // One spelling of the entry section stands for all of them.
        if (array_intersect($excluded, self::ENTRY_SECTIONS) !== []) {
            if (self::isEntryName($name)) {
                return true;
            }

            // The section also holds sales: services, and paid monthly
            // subscriptions, which the dashboard has only from late 2026.
            if (in_array($section, self::ENTRY_SECTIONS, true)) {
                return self::serviceReference($name) === null && ! self::isSubscription($name);
            }
        }

        return $section !== '' && in_array($section, $excluded, true);
    }

    /** The dashboard service this item was, or null when it is not a service. */
    public static function serviceReference(string $name): ?string
    {
        $name = InventoryCategory::normalize($name);

        if (self::isEntryName($name) || preg_match(self::PERSON_NAME, $name) === 1) {
            return null;
        }

        foreach (self::SERVICES as $reference => $pattern) {
            if (preg_match($pattern, $name) === 1) {
                return $reference;
            }
        }

        return null;
    }

    public static function isSubscription(string $name): bool
    {
        return preg_match('/^(اشتراك )?شهري(?!\pL)/u', InventoryCategory::normalize($name)) === 1;
    }

    private static function isEntryName(string $name): bool
    {
        return preg_match(self::ENTRY_NAME, InventoryCategory::normalize($name)) === 1;
    }
}
