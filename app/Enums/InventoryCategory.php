<?php

declare(strict_types=1);

namespace App\Enums;

use ArchTech\Enums\InvokableCases;
use ArchTech\Enums\Values;

/**
 * The only categories an inventory item may carry, the same for every center.
 *
 * The value is the Arabic name itself: it is what the point of sale, the
 * reports and the Excel files show, so stored rows stay readable as they are.
 * Items are never typed in free text: the form and the Excel template offer
 * this list, and InventoryItem refuses anything else on save.
 */
enum InventoryCategory: string
{
    use InvokableCases, Values;

    case HotDrinks = 'مشروبات ساخنة';
    case ColdDrinks = 'مشروبات باردة';
    case Food = 'مأكولات';
    case Stationery = 'قرطاسية';
    case Printing = 'طباعة';
    case Bookings = 'حجوزات';
    case Services = 'خدمات';
    case Admissions = 'دخوليات واشتراكات';
    case RawMaterials = 'مواد أولية';
    case Other = 'أخرى';

    /**
     * Names the centers used before the list existed, mapped to the list.
     * Keys are compared after normalize(). Used only to place items that
     * come from the old sales systems; people always pick from the list.
     */
    private const LEGACY = [
        'كاسه' => self::HotDrinks,
        'مشروبات' => self::HotDrinks,
        'مشروبات مكنه' => self::HotDrinks,
        'مشروبات مجانيه' => self::HotDrinks,
        'مشاريب مجانيه' => self::HotDrinks,
        'مشروبات ومأكولات مجانيه' => self::HotDrinks,
        'ضيافه' => self::HotDrinks,
        'مشروبات بارده' => self::ColdDrinks,
        'مراسم' => self::ColdDrinks,
        'fresa' => self::ColdDrinks,
        'بوفيه' => self::Food,
        'اجنبي' => self::Food,
        'سناكس' => self::Food,
        'حلويات' => self::Food,
        'بسكويت' => self::Food,
        'معجنات' => self::Food,
        'كاندي' => self::Food,
        'عروض' => self::Food,
        'وجبات' => self::Food,
        'اطعمه سريعه التحضير' => self::Food,
        'ورقيات' => self::Printing,
        'events' => self::Bookings,
        'ايفنت' => self::Bookings,
        'اجار قاعات' => self::Bookings,
        'service' => self::Services,
        'services' => self::Services,
        'استعاره كتب' => self::Services,
        'اشتراك نت' => self::Services,
        'دخوليات' => self::Admissions,
        'اشتراك شهري' => self::Admissions,
        'اشتراكات شهريه' => self::Admissions,
        'others' => self::Other,
        'other income' => self::Other,
        'زياده' => self::Other,
    ];

    public function label(): string
    {
        return $this->value;
    }

    /** @return array<string, string> value => label, in list order */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $category) => [$category->value => $category->label()])
            ->all();
    }

    /** The category a typed name means, when it is one of the list (spacing and letter forms ignored). */
    public static function fromName(?string $name): ?self
    {
        $key = self::normalize($name);

        foreach (self::cases() as $category) {
            if (self::normalize($category->value) === $key) {
                return $category;
            }
        }

        return null;
    }

    /**
     * Place a name from the old sales systems on the list: one of the list,
     * a known old name, or «أخرى» for anything else (empty included).
     */
    public static function fromLegacy(?string $name): self
    {
        return self::fromName($name) ?? self::LEGACY[self::normalize($name)] ?? self::Other;
    }

    /** One spelling for names that differ only in spacing, case or Arabic letter forms. */
    public static function normalize(?string $name): string
    {
        $name = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $name)));

        return strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);
    }
}
