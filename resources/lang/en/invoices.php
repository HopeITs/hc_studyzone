<?php

return [

    'labels' => [
        'student_only_hint' => 'Internet, drafting table, micro motor and hall bookings need a registered student.',
        'invoice' => 'Invoice',
        'invoices' => 'Invoices',
        'old_currency_hint' => 'Old currency: :amount SYP',
        'in_stock' => 'in stock',
    ],

    'sections' => [
        'details' => 'Invoice Details',
        'items' => 'Invoice Lines',
    ],

    'fields' => [
        'number' => 'Invoice Number',
        'center' => 'Center',
        'beneficiary_name' => 'Beneficiary Name',
        'student' => 'Student (optional)',
        'student_number' => 'Student Number',
        'payment_method' => 'Payment Method',
        'discount' => 'Discount',
        'note' => 'Note',
        'items' => 'Lines',
        'item' => 'Item',
        'kind' => 'Line Type',
        'inventory_item' => 'Buffet Item',
        'service' => 'Service',
        'quantity' => 'Quantity',
        'unit_price' => 'Unit Price',
        'line_total' => 'Line Total',
        'total' => 'Total',
        'status' => 'Status',
        'items_summary' => 'Invoice Contents',
        'items_count' => 'Lines Count',
        'user' => 'User',
        'created_at' => 'Created At',
        'date_from' => 'From Date',
        'date_to' => 'To Date',
    ],

    'kinds' => [
        'inventory' => 'Buffet Item',
        'service' => 'Service',
    ],

    'status' => [
        'paid' => 'Paid',
        'unpaid' => 'Unpaid',
        'cancelled' => 'Cancelled',
    ],

    'payment_methods' => [
        'cash' => 'Cash',
    ],

    'actions' => [
        'create' => 'New Invoice',
        'collect' => 'Collect',
        'cancel' => 'Cancel',
        'view' => 'View',
        'print' => 'Print',
        'edit' => 'Edit',
        'add_line' => 'Add Line',
    ],

    'print' => [
        'heading' => 'Receipt heading',
        'heading_default' => 'بدل تبرع',
        'heading_placeholder' => 'Type any sentence, or leave it empty',
        'heading_hint' => 'Shown at the top of the receipt and remembered on this device until you change it.',
        'entry_title' => 'Entry receipt',
        'admission' => 'Entry fee: :type',
        'entry_time' => 'Entry time',
    ],

    'legacy_import' => [
        'group' => 'Import',
        'upload' => 'Upload old system (Java) sales',
        'download_template' => 'Download empty template',
        'heading' => 'Import old system sales',
        'description' => 'Upload the Java database Excel export as is (one sheet per table), or the converted sales file, and choose the center the sales belong to. Each old invoice becomes a paid invoice on its date, without stock deduction. Re-uploading a newer file only adds what is new. If there is any error, nothing is saved.',
        'file' => 'Excel file (.xlsx)',
        'new_currency_from' => 'New pound start in the Java POS',
        'new_currency_from_help' => 'First day the POS prices were in the new pound (Homs 2: 2026-07-01). Leave empty when every amount is in the old pound (Damascus 3). Earlier amounts are divided by 100. You will be warned if the file does not match.',
        'excluded_sections' => 'Sections not imported',
        'excluded_sections_help' => 'Java POS sections the dashboard already records as entries. "دخولية" covers every spelling of the section (دخوليات, entries…). Services and monthly subscriptions inside that section are still imported, unless the dashboard already has them. To leave out another section, type its name as in the POS and press Enter.',
        'excluded_body' => 'Excluded: :lines lines worth :total SYP',
        'dashboard_body' => 'Left to the dashboard, which already has them: :lines lines worth :total SYP',
        'steps' => ['file' => 'File', 'review' => 'Review before saving'],
        'preview' => [
            'imported' => 'Will be imported: :total SYP',
            'excluded' => 'Will not be imported: :total SYP',
            'on_dashboard' => 'Not imported because the dashboard already has it: :total SYP (services on the same day, monthly subscriptions from the first day the dashboard registered one)',
            'none_on_dashboard' => 'Nothing in the file is already on the dashboard.',
            'none_imported' => 'There is nothing to import.',
            'none_excluded' => 'No line was left out. If the file has entry fees, go back and type the name of their section.',
            'section' => 'Java section',
            'items' => 'Items',
            'quantity' => 'Quantity',
            'total' => 'Amount',
            'more' => 'and :count more',
            'item_overlap' => 'Warning: the dashboard itself sold goods (buffet, stationery…) worth :total SYP on :days days when Java also sold goods. If the same sales are in both systems, go back and type their section under «Sections not imported», or they will be counted twice.',
            'missing_entries' => 'Warning: :total SYP left out falls on :days days with no entry fees on the dashboard. It will not be imported nor appear in the finance report.',
        ],
        'submit' => 'Import',
        'success' => 'Imported: :created new invoices, :replaced updated, :skipped already present',
        'success_body' => 'Period: :first → :last — :lines lines totalling :total SYP — new items: :items',
        'failed' => 'Nothing was saved — fix these errors in the file and upload again',
        'more_errors' => 'and :count more errors',
        'unreadable' => 'The file could not be read — make sure it is the old system sales file with unchanged headers.',
        'wrong_template' => 'This is not the old system sales file — download the right template.',
    ],
    'messages' => [
        'collect_confirm' => 'The invoice will be collected and items deducted from stock. Are you sure?',
        'cancel_confirm' => 'The invoice will be cancelled, and items returned to stock if it was paid. Are you sure?',
        'collected' => 'Invoice collected successfully',
        'collect_failed' => 'Could not collect the invoice',
        'cancelled' => 'Invoice cancelled',
        'cancel_failed' => 'Could not cancel the invoice',
        'create_failed' => 'Could not create the invoice',
        'update_failed' => 'Could not update the invoice',
    ],

    'errors' => [
        'student_required' => '":service" is for registered students only. Edit the invoice, select the student, then collect it.',
        'month_locked' => 'This month is locked for accounting; the operation is not allowed.',
        'not_unpaid' => 'This operation is only allowed on an unpaid invoice.',
        'already_cancelled' => 'The invoice is already cancelled.',
        'insufficient_stock' => 'Requested quantity of ":item" is not available in stock (available: :available).',
        'no_lines' => 'At least one line is required.',
        'invalid_line' => 'One of the lines is invalid; pick an item or a service and a valid quantity.',
        'item_not_in_center' => 'The selected item is not available or inactive in this center.',
        'no_active_price' => 'This service has no active price in this center.',
        'no_open_shift' => 'This center has no open shift — open one first from the Cash & Shifts page.',
    ],

    'notes' => [
        'entry_return' => 'Visit invoice #:number changed - returned to stock',
        'sale' => 'Sale - invoice #:number',
        'cancellation' => 'Cancellation of invoice #:number - returned to stock',
        'entry_invoice' => 'Entry invoice — updated automatically from the entry\'s services',
    ],

];
