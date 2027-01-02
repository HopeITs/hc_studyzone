<?php

return [

    // Resource names
    'expenses' => 'المصاريف',
    'expense' => 'مصروف',
    'cash_shifts' => 'الصندوق والورديات',
    'cash_shift' => 'وردية صندوق',

    // Expense types
    'expense_types' => [
        'operations' => 'تشغيلية',
        'maintenance' => 'صيانة',
        'warehouse_purchase' => 'شراء مستودع',
        'transport' => 'نقل ومواصلات',
        'hospitality' => 'ضيافة',
        'advance' => 'سلفة',
        'other' => 'أخرى',
    ],

    // Shift status
    'shift_status' => [
        'open' => 'مفتوحة',
        'closed' => 'مغلقة',
    ],

    // Labels
    'labels' => [
        'type' => 'النوع',
        'payee' => 'المدفوع له / المورّد',
        'amount' => 'المبلغ',
        'date' => 'التاريخ',
        'note' => 'ملاحظة',
        'receipt' => 'الإيصال',
        'has_receipt' => 'إيصال مرفق',
        'center' => 'المركز',
        'city' => 'المدينة',
        'user' => 'المستخدم',
        'shift' => 'الوردية',
        'in_shift' => 'ضمن وردية',
        'no_shift' => 'بدون وردية',
        'status' => 'الحالة',
        'opened_at' => 'وقت الفتح',
        'closed_at' => 'وقت الإغلاق',
        'backdated' => 'بأثر رجعي',
        'backdated_entry' => 'إدخال بتاريخ سابق',
        'backdated_entry_hint' => 'لإدخال مبيعات يوم مضى. تبقى وردية اليوم كما هي، وكل فاتورة في هذه الوردية تُسجَّل بتاريخ اليوم الذي تختاره.',
        'shift_day' => 'يوم الوردية',
        'entered_at' => 'وقت الإدخال الفعلي',
        'backdated_entered_at' => 'بأثر رجعي — أُدخلت في :at',
        'opening_cash' => 'رصيد الافتتاح',
        'cash_income' => 'المقبوضات النقدية',
        'invoice_income' => 'مقبوضات الفواتير',
        'admission_fees' => 'رسوم الدخول',
        'subscription_income' => 'اشتراكات شهرية مسجّلة',
        'cash_income_breakdown' => 'فواتير :invoices + رسوم دخول :admission + اشتراكات :subscriptions',
        'expenses_total' => 'إجمالي المصاريف',
        'expected_cash' => 'النقد المتوقع',
        'counted_cash' => 'النقد المعدود',
        'difference' => 'الفرق',
        'closing_note' => 'ملاحظة الإغلاق',
        'from' => 'من',
        'to' => 'إلى',
        'warehouse_items' => 'مواد المستودع',
        'warehouse_items_hint' => 'عند إضافة مواد هنا تُسجَّل حركات شراء في المستودع مرتبطة بهذا المصروف تلقائيًا.',
        'item' => 'المادة',
        'quantity' => 'الكمية',
        'cost' => 'التكلفة',
        'filtered_total' => 'إجمالي المصاريف المعروضة',
        'filtered_count' => 'عدد السجلات: :count',
        'invoices_count' => 'عدد الفواتير',
        'shift_details' => 'تفاصيل الوردية',
        'live_values' => 'القيم الحالية (وردية مفتوحة)',
        'snapshot_values' => 'قيم الإغلاق',
        'original_counted_cash' => 'النقد المعدود الأصلي',
        'correction_note' => 'سبب التصحيح',
        'corrected_by' => 'صحّحه',
        'corrected_at' => 'وقت التصحيح',
        'corrected_counted_cash' => 'النقد المعدود الصحيح',
        'counted_cash_corrected' => 'صُحّح من :from إلى :to',
    ],

    // Shift details page
    'details' => [
        'comparison' => 'المقارنة مع التقرير المالي',
        'comparison_day' => 'التقرير المالي للمركز في يوم :from',
        'comparison_period' => 'التقرير المالي للمركز من :from إلى :to',
        'matches' => 'الوردية مطابقة للتقرير المالي',
        'differs' => 'يوجد فرق بين الوردية والتقرير المالي',
        'line' => 'البند',
        'in_shift' => 'في الوردية',
        'in_report' => 'في التقرير',
        'lines' => [
            'invoices' => 'الفواتير',
            'admissions' => 'الدخوليات والاشتراكات',
            'expenses' => 'المصاريف',
            'net' => 'الصافي',
        ],
        'differences' => 'السجلات الموجودة في واحد منهما فقط',
        'where' => 'أين يوجد',
        'only_report_shift' => 'في التقرير فقط — ضمن الوردية رقم :shift',
        'only_report' => 'في التقرير فقط — خارج هذه الوردية',
        'only_shift' => 'في الوردية فقط — تاريخه خارج أيام التقرير',
        'kind' => 'النوع',
        'kinds' => [
            'invoices' => 'فاتورة',
            'admissions' => 'دخولية',
            'subscriptions' => 'اشتراك شهري',
            'expenses' => 'مصروف',
        ],
        'changed_after_close' => 'تغيّرت سجلات هذه الوردية بعد إغلاقها: الصافي حسب السجلات الحالية يختلف عن قيم الإغلاق بمقدار :amount.',
        'sold' => 'ما بيع في الوردية',
        'invoices' => 'الفواتير',
        'admissions' => 'الدخوليات',
        'subscriptions' => 'الاشتراكات الشهرية المسجّلة',
        'expenses' => 'المصاريف',
        'empty' => 'لا يوجد',
        'no_shift_invoice' => 'بلا وردية، احتُسبت حسب وقتها',
        'time' => 'الوقت',
        'number' => 'الرقم',
        'name' => 'الاسم',
        'contents' => 'المحتوى',
        'admission_type' => 'نوع الدخولية',
        'amount' => 'المبلغ',
        'count_total' => ':count — :total',
    ],

    // Actions
    'actions' => [
        'open_shift' => 'فتح وردية',
        'close_shift' => 'إغلاق الوردية',
        'add_item' => 'إضافة مادة',
        'view_details' => 'تفاصيل الوردية',
        'print_report' => 'طباعة تقرير الإغلاق',
        'view_receipt' => 'عرض الإيصال',
        'correct_counted_cash' => 'تصحيح النقد المعدود',
    ],

    // Shift closing report (print view)
    'print' => [
        'title' => 'تقرير إغلاق وردية',
        'period' => 'الفترة',
        'center' => 'المركز',
        'user' => 'المستخدم',
        'printed_at' => 'تاريخ الطباعة',
    ],

    // Notes written on auto-created records
    'notes' => [
        'warehouse_expense' => 'شراء مستودع — :payee',
    ],

    // Messages / notifications
    'messages' => [
        'shift_opened' => 'تم فتح الوردية بنجاح',
        'shift_closed' => 'تم إغلاق الوردية بنجاح',
        'shift_already_closed' => 'هذه الوردية مغلقة بالفعل',
        'center_has_open_shift' => 'يوجد وردية مفتوحة بالفعل لهذا المركز',
        'center_has_open_backdated_shift' => 'يوجد وردية بتاريخ سابق مفتوحة لهذا المركز — أغلقها قبل فتح يوم آخر.',
        'backdated_shift_opened' => 'تم فتح وردية يوم :day بأثر رجعي',
        'not_allowed' => 'ليست لديك صلاحية لتنفيذ هذا الإجراء',
        'close_shift_confirm' => 'سيتم تثبيت المقبوضات والمصاريف وحساب الفرق. لا يمكن التراجع عن إغلاق الوردية.',
        'correct_counted_cash_hint' => 'للأرقام التي كُتبت خطأً عند الإغلاق (مثلاً بالعملة القديمة). المقبوضات والمصاريف تبقى كما هي، ويُعاد حساب الفرق فقط. الرقم الأصلي والسبب يُحفظان ويظهران في الوردية وتقرير الإغلاق.',
        'counted_cash_corrected' => 'تم تصحيح النقد المعدود',
    ],

    // Dashboard widgets
    'widgets' => [
        'today_sales' => 'مبيعات اليوم',
        'today_expenses' => 'مصاريف اليوم',
        'today_net' => 'صافي اليوم',
        'today_invoices' => 'عدد فواتير اليوم',
        'low_stock_items' => 'أصناف تحت الحد',
        'daily_revenue' => 'الإيرادات اليومية',
        'revenue' => 'الإيرادات',
        'sales_by_category' => 'المبيعات حسب الفئة',
        'sales' => 'المبيعات',
        'last_7_days' => 'آخر 7 أيام',
        'last_30_days' => 'آخر 30 يومًا',
        'dashboard_filters' => 'حسب فلاتر اللوحة',
    ],

    // Validation
    'validation' => [
        'month_locked' => 'لا يمكن التسجيل في شهر مقفل',
        'shift_day_in_future' => 'لا يمكن فتح وردية بتاريخ في المستقبل',
        'invalid_item' => 'مادة غير صالحة أو لا تتبع هذا المركز',
        'invalid_quantity' => 'الكمية يجب أن تكون 1 على الأقل',
        'invalid_cost' => 'التكلفة لا يمكن أن تكون سالبة',
        'no_open_shift' => 'لا توجد وردية مفتوحة لهذا المركز — افتح وردية أولاً من صفحة الصندوق والورديات.',
        'note_required_on_difference' => 'الفرق لا يساوي صفراً — يجب كتابة ملاحظة توضيحية.',
        'correction_reason_required' => 'اكتب سبب التصحيح.',
        'counted_cash_negative' => 'النقد المعدود لا يمكن أن يكون سالباً.',
        'correct_open_shift' => 'الوردية ما زالت مفتوحة — أغلقها أولاً.',
    ],

];
