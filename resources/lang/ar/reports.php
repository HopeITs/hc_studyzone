<?php

return [

    'financial' => [
        'title' => 'التقرير المالي',
    ],

    'filters' => [
        'from' => 'من تاريخ',
        'to' => 'إلى تاريخ',
        'center' => 'المركز',
        'all_centers' => 'كل المراكز',
        'all_city_centers' => 'كل مراكز مدينتك',
        'movement' => 'نوع الحركة',
        'movements' => [
            'all' => 'الكل',
            'income' => 'الإيرادات',
            'expenses' => 'المصاريف',
        ],
        'category' => 'الفئة',
        'all_categories' => 'كل الفئات',
        'income_categories' => 'فئات الإيرادات',
        'expense_categories' => 'فئات المصاريف',
    ],

    'totals' => [
        'income' => 'إجمالي الإيرادات',
        'expenses' => 'إجمالي المصاريف',
        'net' => 'الصافي',
    ],

    'table' => [
        'date' => 'التاريخ',
        'type' => 'النوع',
        'reference' => 'المرجع',
        'description' => 'البيان',
        'category' => 'الفئة',
        'center' => 'المركز',
        'amount' => 'المبلغ',
        'empty' => 'لا توجد حركات مطابقة للفلاتر المحددة',
    ],

    'admission' => [
        'admission_daily' => 'رسوم الدخول اليومي',
        'admission_daily_description' => 'عدد الدخوليات اليومية: ',
        'admission_daily_reduced' => 'رسوم الدخول اليومي المخفّض',
        'admission_daily_reduced_description' => 'عدد الدخوليات اليومية المخفّضة: ',
        'admission_monthly' => 'الاشتراكات الشهرية',
        'admission_monthly_description' => 'عدد الاشتراكات الشهرية المدفوعة: ',
        'registered_subscriptions_description' => 'عدد الاشتراكات الشهرية المسجّلة للطلاب: ',
    ],
    'kinds' => [
        'income' => 'إيراد',
        'expense' => 'مصروف',
    ],

    'actions' => [
        'old_currency' => 'تبديل عرض العملة القديمة',
        'print' => 'طباعة',
        'daily_summary' => 'إيصال ملخص اليوم',
    ],

    'cards' => [
        'entries' => 'الدخوليات',
        'free_entries' => 'الدخوليات المجانية',
        'drinks' => 'المشروبات',
        'food' => 'المأكولات',
        'details' => 'التفاصيل',
    ],

    'archive' => [
        'title' => 'أرشيف المواد',
        'empty' => 'لا توجد مبيعات أو دخوليات في هذه الفترة',
        'name' => 'الاسم',
        'type' => 'النوع',
        'unit' => 'الوحدة',
        'price' => 'السعر',
        'quantity' => 'الكمية',
        'total' => 'المجموع',
        'group_total' => 'مجموع :group',
        'visit' => 'دخول',
        'invoice' => 'فاتورة',
        'unitemized' => 'فواتير بلا تفاصيل مواد',
        'footer' => [
            'food' => 'المأكولات',
            'drinks' => 'المشروبات',
            'other' => 'أخرى',
            'total' => 'المجموع',
            'discounts' => 'الحسومات',
            'net' => 'الصافي بعد الحسم',
        ],
    ],

    'expenses' => [
        'title' => 'المصاريف',
        'empty' => 'لا توجد مصاريف في هذه الفترة',
    ],

    'summary' => [
        'title' => 'ملخص اليوم',
        'date' => 'التاريخ',
        'center' => 'المركز',
        'quantity' => 'الكمية',
        'item' => 'المادة',
        'price' => 'السعر',
        'total' => 'المجموع',
        'grand_total' => 'المجموع النهائي',
        'discounts' => 'الحسومات',
        'income' => 'صافي الإيرادات',
        'expenses' => 'المصاريف',
        'net' => 'الصافي',
        'entries' => 'عدد الدخوليات',
        'free_entries' => 'منها مجانية',
        'user' => 'طبع بواسطة',
        'printed_at' => 'وقت الطباعة',
        'empty' => 'لا توجد حركات',
    ],

    'old_currency' => [
        'on' => 'مفعّل',
        'note' => 'عرض العملة القديمة مفعّل — القيم مضروبة ×100 للعرض فقط',
    ],

    'print' => [
        'title' => 'التقرير المالي',
        'period' => 'الفترة',
        'center' => 'المركز',
        'printed_at' => 'تاريخ الطباعة',
    ],

];
