<?php

return [

    // Resource names
    'expenses' => 'Expenses',
    'expense' => 'Expense',
    'cash_shifts' => 'Cash & Shifts',
    'cash_shift' => 'Cash Shift',

    // Expense types
    'expense_types' => [
        'operations' => 'Operations',
        'maintenance' => 'Maintenance',
        'warehouse_purchase' => 'Warehouse Purchase',
        'transport' => 'Transport',
        'hospitality' => 'Hospitality',
        'advance' => 'Advance',
        'other' => 'Other',
    ],

    // Shift status
    'shift_status' => [
        'open' => 'Open',
        'closed' => 'Closed',
    ],

    // Labels
    'labels' => [
        'type' => 'Type',
        'payee' => 'Payee / Supplier',
        'amount' => 'Amount',
        'date' => 'Date',
        'note' => 'Note',
        'receipt' => 'Receipt',
        'has_receipt' => 'Has Receipt',
        'center' => 'Center',
        'city' => 'City',
        'user' => 'User',
        'shift' => 'Shift',
        'in_shift' => 'In Shift',
        'no_shift' => 'No Shift',
        'status' => 'Status',
        'opened_at' => 'Opened At',
        'closed_at' => 'Closed At',
        'backdated' => 'Backdated',
        'backdated_entry' => 'Enter a past day',
        'backdated_entry_hint' => "For a past day's sales. Today's shift is untouched; every invoice in this shift is recorded on the day you pick.",
        'shift_day' => 'Shift day',
        'entered_at' => 'Actually entered at',
        'backdated_entered_at' => 'Backdated — entered :at',
        'opening_cash' => 'Opening Cash',
        'cash_income' => 'Cash Income',
        'invoice_income' => 'Invoice Income',
        'admission_fees' => 'Entry Fees',
        'subscription_income' => 'Registered subscriptions',
        'cash_income_breakdown' => 'Invoices :invoices + entry fees :admission + subscriptions :subscriptions',
        'expenses_total' => 'Total Expenses',
        'expected_cash' => 'Expected Cash',
        'counted_cash' => 'Counted Cash',
        'difference' => 'Difference',
        'closing_note' => 'Closing Note',
        'from' => 'From',
        'to' => 'To',
        'warehouse_items' => 'Warehouse Items',
        'warehouse_items_hint' => 'Items added here automatically create purchase stock movements linked to this expense.',
        'item' => 'Item',
        'quantity' => 'Quantity',
        'cost' => 'Cost',
        'filtered_total' => 'Total of Shown Expenses',
        'filtered_count' => 'Records: :count',
        'invoices_count' => 'Invoices Count',
        'shift_details' => 'Shift Details',
        'live_values' => 'Live Values (Open Shift)',
        'snapshot_values' => 'Closing Snapshot',
        'original_counted_cash' => 'Original counted cash',
        'correction_note' => 'Correction reason',
        'corrected_by' => 'Corrected by',
        'corrected_at' => 'Corrected at',
        'corrected_counted_cash' => 'Correct counted cash',
        'counted_cash_corrected' => 'Corrected from :from to :to',
    ],

    // Shift details page
    'details' => [
        'comparison' => 'Compared with the financial report',
        'comparison_day' => "The center's financial report on :from",
        'comparison_period' => "The center's financial report from :from to :to",
        'matches' => 'The shift matches the financial report',
        'differs' => 'The shift and the financial report differ',
        'line' => 'Line',
        'in_shift' => 'In the shift',
        'in_report' => 'In the report',
        'lines' => [
            'invoices' => 'Invoices',
            'admissions' => 'Entries and subscriptions',
            'expenses' => 'Expenses',
            'net' => 'Net',
        ],
        'differences' => 'Records found in only one of them',
        'where' => 'Found in',
        'only_report_shift' => 'Report only — belongs to shift no. :shift',
        'only_report' => 'Report only — outside this shift',
        'only_shift' => "Shift only — dated outside the report's days",
        'kind' => 'Kind',
        'kinds' => [
            'invoices' => 'Invoice',
            'admissions' => 'Entry',
            'subscriptions' => 'Monthly subscription',
            'expenses' => 'Expense',
        ],
        'changed_after_close' => 'Records of this shift changed after it was closed: the net of the current records differs from the closing values by :amount.',
        'sold' => 'Sold during the shift',
        'invoices' => 'Invoices',
        'admissions' => 'Entries',
        'subscriptions' => 'Registered monthly subscriptions',
        'expenses' => 'Expenses',
        'empty' => 'None',
        'no_shift_invoice' => 'No shift, counted by its time',
        'time' => 'Time',
        'number' => 'Number',
        'name' => 'Name',
        'contents' => 'Contents',
        'admission_type' => 'Entry type',
        'amount' => 'Amount',
        'count_total' => ':count — :total',
    ],

    // Actions
    'actions' => [
        'open_shift' => 'Open Shift',
        'close_shift' => 'Close Shift',
        'add_item' => 'Add Item',
        'view_details' => 'Shift Details',
        'print_report' => 'Print Closing Report',
        'view_receipt' => 'View Receipt',
        'correct_counted_cash' => 'Correct counted cash',
    ],

    // Shift closing report (print view)
    'print' => [
        'title' => 'Shift Closing Report',
        'period' => 'Period',
        'center' => 'Center',
        'user' => 'User',
        'printed_at' => 'Printed At',
    ],

    // Notes written on auto-created records
    'notes' => [
        'warehouse_expense' => 'Warehouse purchase — :payee',
    ],

    // Messages / notifications
    'messages' => [
        'shift_opened' => 'Shift opened successfully',
        'shift_closed' => 'Shift closed successfully',
        'shift_already_closed' => 'This shift is already closed',
        'center_has_open_shift' => 'This center already has an open shift',
        'center_has_open_backdated_shift' => 'This center already has an open backdated shift — close it before opening another day.',
        'backdated_shift_opened' => 'Backdated shift opened for :day',
        'not_allowed' => 'You are not allowed to perform this action',
        'close_shift_confirm' => 'Cash income and expenses will be snapshotted and the difference calculated. Closing a shift cannot be undone.',
        'correct_counted_cash_hint' => 'For a number typed wrong at the close (e.g. in the old pound). Income and expenses stay as they are; only the difference is recalculated. The original number and the reason are kept and shown on the shift and its close report.',
        'counted_cash_corrected' => 'Counted cash corrected',
    ],

    // Dashboard widgets
    'widgets' => [
        'today_sales' => "Today's Sales",
        'today_expenses' => "Today's Expenses",
        'today_net' => "Today's Net",
        'today_invoices' => "Today's Invoices",
        'low_stock_items' => 'Items Below Min Stock',
        'daily_revenue' => 'Daily Revenue',
        'revenue' => 'Revenue',
        'sales_by_category' => 'Sales by Category',
        'sales' => 'Sales',
        'last_7_days' => 'Last 7 Days',
        'last_30_days' => 'Last 30 Days',
        'dashboard_filters' => 'By Dashboard Filters',
    ],

    // Validation
    'validation' => [
        'shift_day_in_future' => 'A shift cannot be opened on a future day',
        'month_locked' => 'Cannot record in a locked month',
        'invalid_item' => 'Invalid item, or the item belongs to another center',
        'invalid_quantity' => 'Quantity must be at least 1',
        'invalid_cost' => 'Cost cannot be negative',
        'no_open_shift' => 'This center has no open shift — open one first from the Cash & Shifts page.',
        'note_required_on_difference' => 'The difference is not zero — an explanatory note is required.',
        'correction_reason_required' => 'Write the reason for the correction.',
        'counted_cash_negative' => 'Counted cash cannot be negative.',
        'correct_open_shift' => 'The shift is still open — close it first.',
    ],

];
