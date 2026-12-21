<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Service;
use Illuminate\Validation\ValidationException;

/**
 * Sorts the point-of-sale catalog into its tabs and says who may buy what.
 *
 * Services are sorted by their reference (use_printer, reservation, …), not
 * by their category name, because service categories describe how a service
 * is billed (day / hour / paper), not what it is. Anything new or unknown
 * still gets a tab, so a service or item added later is never hidden.
 */
final class PosCatalog
{
    public const ADMISSIONS = 'دخوليات';

    public const PRINTING = 'طباعة';

    public const STATIONERY = 'قرطاسية';

    public const DRINKS = 'مشروبات';

    public const FOOD = 'مأكولات';

    public const BOOKINGS = 'حجوزات';

    public const SERVICES = 'خدمات';

    /** Fixed tabs, in display order. Category names are data, not UI strings. */
    public const TABS = [
        self::ADMISSIONS,
        self::PRINTING,
        self::STATIONERY,
        self::DRINKS,
        self::FOOD,
        self::BOOKINGS,
        self::SERVICES,
    ];

    /** Services sold only to a registered student. */
    public const STUDENT_ONLY_REFERENCES = ['use_internet', 'reservation', 'use_drawer', 'use_mecrator'];

    /** Services better linked to a registered student; a walk-in is still allowed. */
    public const PREFER_STUDENT_REFERENCES = ['use_printer', 'use_plotter'];

    public const RULE_ANY = 'any';

    public const RULE_PREFER_STUDENT = 'prefer_student';

    public const RULE_STUDENT = 'student';

    private const SERVICE_TABS = [
        'use_printer' => self::PRINTING,
        'use_plotter' => self::PRINTING,
        'stationary' => self::STATIONERY,
        'reservation' => self::BOOKINGS,
    ];

    /** Inventory category names that belong to a fixed tab under another name. */
    private const ITEM_ALIASES = [
        'سناكس' => self::FOOD,
        'حلويات' => self::FOOD,
        'وجبات' => self::FOOD,
        'مأكولات خفيفة' => self::FOOD,
        // The categories the centers actually use for their buffet stock.
        'بوفيه' => self::FOOD,
        'أجنبي' => self::FOOD,
        'كاسة' => self::DRINKS,
    ];

    /** The tab of a service. Unknown references fall into «خدمات». */
    public static function tabForService(?string $reference, ?string $categoryName): string
    {
        if ($reference !== null && isset(self::SERVICE_TABS[$reference])) {
            return self::SERVICE_TABS[$reference];
        }

        $categoryName = trim((string) $categoryName);

        if ($categoryName !== '' && $categoryName !== self::ADMISSIONS && in_array($categoryName, self::TABS, true)) {
            return $categoryName;
        }

        return self::SERVICES;
    }

    /**
     * The tab of an inventory item: a fixed tab when its category matches one
     * (exactly, by alias, or as a prefix like «مشروبات ساخنة»), otherwise its
     * own category name, shown as an extra tab. Null when it has no category.
     */
    public static function tabForItem(?string $category): ?string
    {
        $category = trim((string) $category);

        if ($category === '') {
            return null;
        }

        if (isset(self::ITEM_ALIASES[$category])) {
            return self::ITEM_ALIASES[$category];
        }

        foreach (self::TABS as $tab) {
            if ($tab !== self::ADMISSIONS && ($category === $tab || str_starts_with($category, $tab.' '))) {
                return $tab;
            }
        }

        return $category;
    }

    /** Who may buy a service with this reference: one of the RULE_* constants. */
    public static function ruleForReference(?string $reference): string
    {
        return match (true) {
            in_array($reference, self::STUDENT_ONLY_REFERENCES, true) => self::RULE_STUDENT,
            in_array($reference, self::PREFER_STUDENT_REFERENCES, true) => self::RULE_PREFER_STUDENT,
            default => self::RULE_ANY,
        };
    }

    /**
     * Refuse services sold only to a registered student. Call it for every
     * sale that has no student, whatever screen it comes from.
     *
     * @param  array<int, int|string|null>  $serviceIds
     *
     * @throws ValidationException
     */
    public static function assertNoStudentOnlyServices(array $serviceIds, string $field = 'pos', string $message = 'pos.errors.student_required'): void
    {
        $serviceIds = array_values(array_filter($serviceIds));

        if ($serviceIds === []) {
            return;
        }

        $service = Service::query()
            ->whereIn('id', $serviceIds)
            ->whereIn('reference_column_name', self::STUDENT_ONLY_REFERENCES)
            ->first(['id', 'name']);

        if ($service !== null) {
            throw ValidationException::withMessages([$field => __($message, ['service' => $service->name])]);
        }
    }

    /**
     * The strictest rule among several references.
     *
     * @param  iterable<?string>  $references
     */
    public static function strictestRule(iterable $references): string
    {
        $rule = self::RULE_ANY;

        foreach ($references as $reference) {
            $current = self::ruleForReference($reference);

            if ($current === self::RULE_STUDENT) {
                return self::RULE_STUDENT;
            }

            if ($current === self::RULE_PREFER_STUDENT) {
                $rule = self::RULE_PREFER_STUDENT;
            }
        }

        return $rule;
    }
}
