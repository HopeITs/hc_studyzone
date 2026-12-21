<?php

return [
    'item' => 'مادة',
    'items' => 'مخزون البوفيه',

    'fields' => [
        'service' => 'تُباع كخدمة (اختياري)',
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
        'min_stock_threshold_in' => 'الحد الأدنى للمخزون (بال:unit)',
        'buy_by' => 'الشراء حسب',
        'quantity_in' => 'الكمية (بال:unit)',
        'price_mode' => 'طريقة إدخال المبلغ',
        'price_each' => 'سعر كل :unit',
    ],

    'sections' => [
        'units' => 'الوحدات والتعبئة',
        'units_hint' => 'إذا كانت المادة تُشترى بالعلبة أو الكرتونة وتُباع بالقطعة، فاختر وحدة الشراء وأدخل عدد القطع التي تحتويها.',
        'prices' => 'الأسعار والحد الأدنى للمخزون',
        'opening' => 'الكمية المشتراة الآن (اختياري)',
        'opening_hint' => 'إذا اشتُريت هذه المادة الآن، فأدخل الكمية والمبلغ لتُضاف إلى المخزون عند حفظ المادة. اترك هذا القسم فارغاً إذا لم يتم الشراء بعد.',
    ],

    'summary' => [
        'units' => '= :count :unit',
        'pack_price' => 'سعر ال:pack: :price',
        'unit_cost' => 'كلفة ال:unit ≈ :price',
        'total' => 'الإجمالي: :total',
    ],

    'validation' => [
        'service_taken' => 'هذه الخدمة مربوطة بمادة أخرى في المركز نفسه.',
        'invalid_units_per_pack' => 'يجب أن يكون عدد القطع في وحدة الشراء 1 أو أكثر',
        'invalid_category' => 'التصنيف «:name» غير موجود في القائمة. اختر تصنيفاً من القائمة المنسدلة.',
    ],

    'units' => [
        'piece' => 'قطعة',
        'box' => 'علبة',
        'kg' => 'كغ',
        'ream' => 'رزمة',
        'meter' => 'متر',
        'carton' => 'كرتونة',
        'pack' => 'حزمة',
        'bag' => 'كيس',
        'bottle' => 'عبوة',
        'sheet' => 'ورقة',
        'gram' => 'غرام',
        'liter' => 'ليتر',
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
        'out_of_stock' => 'نفد من المخزون',
    ],

    'helpers' => [
        'service' => 'للقرطاسية المعرّفة كخدمة: اختر الخدمة لتُخصم هذه المادة من المخزون مع كل بيع لها. السعر يبقى سعر الخدمة.',
        'old_currency' => 'بالليرة الجديدة — القيمة بالليرة القديمة = القيمة × 100',
        'same_as_sale_unit' => 'وحدة البيع نفسها',
        'pack_summary' => '1 :pack = :count :unit',
        'no_pack_summary' => 'تُشترى وتُباع بال:unit',
        'stock_in_sale_unit' => 'يُحسب المخزون والبيع والجرد دائماً بوحدة البيع.',
        'pack_short' => ':pack (:count :unit)',
        'pack_cost' => 'كلفة ال:pack ≈ :cost',
        'units_per_pack_once' => 'إذا كان عدد القطع في هذه الشحنة مختلفاً فعدّله هنا، ولن يتغيّر تعريف المادة.',
        'counted_quantity' => 'أدخل الكمية الفعلية التي تم عدّها أثناء الجرد، وسيسجّل النظام حركة تسوية بالفرق تلقائياً',
    ],

    'messages' => [
        'purchase_recorded' => 'تم تسجيل الشراء بنجاح',
        'adjustment_recorded' => 'تم تسجيل التسوية بنجاح',
        'adjustment_no_difference' => 'لا يوجد فرق بين الكمية المدخلة والمخزون الحالي — لم تُسجّل أي حركة',
    ],
];
