<?php

return [
    'item' => 'مادة',
    'items' => 'مخزون البوفيه',

    'fields' => [
        'name' => 'اسم المادة',
        'category' => 'التصنيف',
        'unit' => 'الوحدة',
        'purchase_cost' => 'كلفة الشراء',
        'sale_price' => 'سعر المبيع',
        'min_stock_threshold' => 'حد المخزون الأدنى',
        'supplier' => 'المورّد',
        'last_purchase_date' => 'تاريخ آخر شراء',
        'is_active' => 'فعّال',
        'center' => 'المركز',
        'current_stock' => 'المخزون الحالي',
        'created_at' => 'التاريخ',
        'type' => 'نوع الحركة',
        'quantity' => 'الكمية',
        'counted_quantity' => 'الكمية الفعلية بعد الجرد',
        'total_cost' => 'الكلفة الإجمالية',
        'cost' => 'الكلفة',
        'user' => 'المستخدم',
        'invoice' => 'فاتورة',
        'note' => 'ملاحظة',
        'sale_unit' => 'وحدة البيع والمخزون',
        'purchase_unit' => 'وحدة الشراء',
        'units_per_purchase' => 'كم :unit في كل :pack؟',
        'purchase_cost_per' => 'كلفة الشراء (لكل :unit)',
        'sale_price_per' => 'سعر المبيع (لكل :unit)',
        'min_stock_threshold_in' => 'حد المخزون الأدنى (:unit)',
        'buy_by' => 'اشتريت بـ',
        'quantity_in' => 'الكمية (:unit)',
        'price_mode' => 'المبلغ اللي بدك تدخله',
        'price_each' => 'سعر كل :unit',
    ],

    'sections' => [
        'units' => 'الوحدات والتعبئة',
        'units_hint' => 'إذا المادة بتنشرى بعلبة أو كرتونة وبتنباع بالقطعة، اختار وحدة الشراء واكتب كم قطعة فيها.',
        'prices' => 'الأسعار والحد الأدنى',
    ],

    'summary' => [
        'units' => '= :count :unit',
        'pack_price' => 'سعر الـ:pack :price',
        'unit_cost' => 'كلفة الـ:unit ≈ :price',
        'total' => 'الإجمالي :total',
    ],

    'validation' => [
        'invalid_units_per_pack' => 'عدد القطع في وحدة الشراء لازم يكون 1 أو أكثر',
    ],

    'units' => [
        'piece' => 'قطعة',
        'box' => 'علبة',
        'kg' => 'كغ',
        'ream' => 'رزمة',
        'meter' => 'متر',
        'carton' => 'كرتونة',
        'pack' => 'ربطة',
        'bag' => 'كيس',
        'bottle' => 'عبوة',
        'sheet' => 'ورقة',
        'gram' => 'غرام',
    ],

    'movement_types' => [
        'purchase' => 'شراء',
        'sale' => 'بيع',
        'adjustment' => 'تسوية',
        'team_allocation' => 'مخصصات الفريق',
    ],

    'movements' => [
        'title' => 'حركات المخزون',
    ],

    'actions' => [
        'add_purchase' => 'إضافة شراء',
        'adjustment' => 'تسوية جرد',
        'export' => 'تصدير إلى Excel',
        'import' => 'استيراد من Excel',
    ],

    'import' => [
        'upload' => 'رفع ملف Excel',
        'download_template' => 'تنزيل النموذج الفارغ',
        'heading' => 'استيراد المواد من Excel',
        'description' => 'استخدم النموذج الفارغ: سطر لكل مادة. الكمية الحالية تُسجَّل كرصيد افتتاحي. إذا وُجد أي خطأ لن يُحفظ شيء.',
        'file' => 'ملف Excel (.xlsx)',
        'submit' => 'استيراد',
        'success' => 'تم استيراد :count مادة بنجاح',
        'failed' => 'لم يُحفظ أي شيء — صحّح هذه الأخطاء في الملف ثم أعد الرفع',
        'more_errors' => 'و :count أخطاء أخرى',
        'unreadable' => 'تعذّرت قراءة الملف — تأكد أنه نموذج المواد والمستودع بدون تغيير العناوين.',
        'wrong_template' => 'هذا ليس نموذج المواد والمستودع — حمّل النموذج الصحيح من زر التنزيل.',
    ],

    'filters' => [
        'all' => 'الكل',
        'active' => 'فعّال',
        'inactive' => 'غير فعّال',
        'category' => 'التصنيف',
        'unit' => 'الوحدة',
        'stock_status' => 'حالة المخزون',
        'below_threshold' => 'تحت الحد الأدنى',
        'in_stock' => 'متوفر',
        'out_of_stock' => 'نفذ من المخزون',
    ],

    'helpers' => [
        'old_currency' => 'بالليرة الجديدة — القيمة بالليرة القديمة = القيمة × 100',
        'same_as_sale_unit' => 'نفس وحدة البيع',
        'pack_summary' => '1 :pack = :count :unit',
        'no_pack_summary' => 'بتنشرى وبتنباع بالـ:unit',
        'stock_in_sale_unit' => 'المخزون والبيع والجرد دايماً بوحدة البيع.',
        'pack_short' => ':pack (:count :unit)',
        'pack_cost' => 'كلفة الـ:pack ≈ :cost',
        'units_per_pack_once' => 'إذا هالشروة فيها عدد مختلف عدّله هون — تعريف المادة ما بيتغيّر',
        'counted_quantity' => 'أدخل الكمية الفعلية التي تم عدّها أثناء الجرد، وسيسجّل النظام حركة تسوية بالفرق تلقائياً',
    ],

    'messages' => [
        'purchase_recorded' => 'تم تسجيل الشراء بنجاح',
        'adjustment_recorded' => 'تم تسجيل التسوية بنجاح',
        'adjustment_no_difference' => 'لا يوجد فرق بين الكمية المدخلة والمخزون الحالي — لم تُسجّل أي حركة',
    ],
];
