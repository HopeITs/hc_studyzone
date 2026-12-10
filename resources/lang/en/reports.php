<?php

return [

    'financial' => [
        'title' => 'Financial Report',
    ],

    'filters' => [
        'from' => 'From date',
        'to' => 'To date',
        'center' => 'Center',
        'all_centers' => 'All centers',
        'all_city_centers' => 'All centers in your city',
        'movement' => 'Movement type',
        'movements' => [
            'all' => 'All',
            'income' => 'Income',
            'expenses' => 'Expenses',
        ],
        'category' => 'Category',
        'all_categories' => 'All categories',
        'income_categories' => 'Income categories',
        'expense_categories' => 'Expense categories',
    ],

    'totals' => [
        'income' => 'Total income',
        'expenses' => 'Total expenses',
        'net' => 'Net',
    ],

    'table' => [
        'date' => 'Date',
        'type' => 'Type',
        'reference' => 'Reference',
        'description' => 'Description',
        'category' => 'Category',
        'center' => 'Center',
        'amount' => 'Amount',
        'empty' => 'No movements match the selected filters',
    ],

    'admission' => [
        'admission_daily' => 'Daily admission fees',
        'admission_daily_description' => 'Daily entries: ',
        'admission_daily_reduced' => 'Reduced daily admission fees',
        'admission_daily_reduced_description' => 'Reduced daily entries: ',
        'admission_monthly' => 'Monthly subscriptions',
        'admission_monthly_description' => 'Paid monthly subscriptions: ',
        'registered_subscriptions_description' => 'Monthly subscriptions registered for students: ',
    ],
    'kinds' => [
        'income' => 'Income',
        'expense' => 'Expense',
    ],

    'actions' => [
        'old_currency' => 'Toggle old-currency display',
        'print' => 'Print',
        'daily_summary' => 'Daily summary receipt',
    ],

    'cards' => [
        'entries' => 'Entries',
        'free_entries' => 'Free entries',
        'drinks' => 'Drinks',
        'food' => 'Food',
        'details' => 'Details',
    ],

    'archive' => [
        'title' => 'Materials archive',
        'empty' => 'No sales or entries in this period',
        'name' => 'Name',
        'type' => 'Type',
        'unit' => 'Unit',
        'price' => 'Price',
        'quantity' => 'Quantity',
        'total' => 'Total',
        'group_total' => ':group total',
        'visit' => 'Visit',
        'invoice' => 'Invoice',
        'unitemized' => 'Invoices without item lines',
        'footer' => [
            'food' => 'Food',
            'drinks' => 'Drinks',
            'other' => 'Other',
            'total' => 'Total',
            'discounts' => 'Discounts',
            'net' => 'Net after discounts',
        ],
    ],

    'expenses' => [
        'title' => 'Expenses',
        'empty' => 'No expenses in this period',
    ],

    'summary' => [
        'title' => 'Daily summary',
        'date' => 'Date',
        'center' => 'Center',
        'quantity' => 'Qty',
        'item' => 'Item',
        'price' => 'Price',
        'total' => 'Total',
        'grand_total' => 'Grand total',
        'discounts' => 'Discounts',
        'income' => 'Net income',
        'expenses' => 'Expenses',
        'net' => 'Net',
        'entries' => 'Entries',
        'free_entries' => 'of which free',
        'user' => 'Printed by',
        'printed_at' => 'Printed at',
        'empty' => 'No movements',
    ],

    'old_currency' => [
        'on' => 'On',
        'note' => 'Old-currency display is on — values are multiplied ×100 for display only',
    ],

    'print' => [
        'title' => 'Financial Report',
        'period' => 'Period',
        'center' => 'Center',
        'printed_at' => 'Printed at',
    ],

];
