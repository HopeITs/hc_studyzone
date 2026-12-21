<?php

return [

    'title' => 'Point of Sale',

    'catalog' => [
        'all' => 'All',
        'search_placeholder' => 'Search for an item or service…',
        'empty' => 'No matching items or services',
        'stock' => 'Stock',
    ],

    'cart' => [
        'title' => 'Current Invoice',
        'empty' => 'No lines added yet — pick from the catalog',
        'remove' => 'Remove line',
    ],

    'fields' => [
        'center' => 'Center',
        'discount_type' => 'Discount Type',
        'recipient' => 'Recipient Name',
        'items' => 'Items',
        'student_search' => 'Find a Student',
        'student_search_placeholder' => 'Search by name, surname, or phone…',
        'beneficiary_type' => 'Customer',
        'student' => 'Registered student',
        'walk_in' => 'Walk-in customer',
        'optional_beneficiary_name' => 'Beneficiary name (optional)',
        'additional_details' => 'Additional details',
    ],

    'discount_types' => [
        'amount' => 'Amount',
        'percent' => 'Percent',
    ],

    'summary' => [
        'subtotal' => 'Subtotal before discount',
    ],

    'actions' => [
        'register_visit' => 'Register visit and add services',
        'refresh_visit' => 'Check again',
        'collect_and_issue' => 'Collect & Issue',
        'save_unpaid' => 'Save Unpaid',
        'clear' => 'Clear',
        'unpaid_invoices' => 'Unpaid Invoices',
        'team_allocation' => 'Team Allocations',
        'clear_student' => 'Unlink student',
    ],

    'messages' => [
        'student_has_no_visit' => 'This student has no visit today at this center.',
        'student_has_visit' => 'A visit is registered today at this center.',
        'register_visit_hint' => 'The visit form opens in a new tab. After saving, return here and choose “Check again”.',
        'visit_registration_unavailable' => 'Check that the student profile is complete and you have permission to register a visit.',
        'select_center' => 'Select a center first',
        'cart_empty' => 'The invoice is empty — add at least one line',
        'beneficiary_required' => 'The beneficiary name is required',
        'collected' => 'Invoice #:number collected and issued',
        'saved_unpaid' => 'Invoice #:number saved as unpaid',
        'allocation_recorded' => 'Team allocation recorded and deducted from stock',
        'failed' => 'The operation could not be completed',
        'no_students_found' => 'No matching student. Try the first name and surname, or search by phone.',
        'select_student' => 'Select a student from the search results.',
        'refine_student_search' => 'Add a surname to narrow the results.',
        'student_only' => 'Internet, drafting table, micro motor, hall bookings and admissions are for registered students only — find the student.',
        'printing_prefers_student' => 'Printing is better linked to a registered student. You can still record it for a walk-in customer.',
    ],

    'new_student' => [
        'register' => 'Register a new student',
        'hint' => 'The student form opens in a new tab and this invoice stays as it is. After saving, come back and search for the student here.',
        'no_permission' => 'You may not add students — ask an administrator to register the student, then search again.',
    ],

    'rules' => [
        'student_only_badge' => 'Registered student only',
    ],

    'admission' => [
        'tab_hint' => 'Pick the admission category, then find the student (even one with no visit yet). The fee is recorded on the visit itself, not on this invoice.',
        'price_on_form' => 'Priced on the visit form',
        'selected' => 'Admission: :type',
        'pick_student' => 'Find the registered student in the search below.',
        'register_hint' => 'The visit form opens in a new tab with this center and category. After saving, come back and choose “Check again”.',
        'register' => 'Register :type admission',
        'cancel' => 'Cancel admission',
    ],

    'unpaid' => [
        'empty' => 'No unpaid invoices',
    ],

    'entry' => [
        'drinks' => 'Purchased drinks',
        'has_entry_today' => 'Has an entry today — services are added to it automatically',
        'no_entry_today' => 'No entry today',
        'confirm_heading' => 'Warning: This transaction is not linked to a visit',
        'confirm_no_entry' => 'There is no visit for this customer today at this center. Continue without linking this transaction to a visit?',
        'confirm_submit' => 'Continue without an entry',
    ],

    'shift_switch' => [
        'label' => 'Shift the sales go to',
        'today' => "Today's shift",
        'backdated' => ':day shift (backdated)',
        'banner' => 'You are entering sales for :day. Every invoice collected here is recorded on that day.',
    ],

    'errors' => [
        'daily_service_quantity' => 'A daily service is recorded once with a quantity of one.',
        'entry_has_sales' => 'This entry has paid sales. Cancel the linked invoices before deleting it or changing its date or center.',
        'already_on_entry' => '":service" is already on the student\'s entry today — nothing was done.',
        'entry_service_from_pos' => 'This service was paid at the point of sale — cancel its invoice there to change it.',
        'month_locked' => 'This month is locked for accounting; no sales or hand-outs are allowed in it.',
        'backdated_not_allowed' => 'You are not allowed to enter sales for a past day.',
        'backdated_shift_unavailable' => 'The backdated shift is no longer open. The invoice was not recorded.',
        'backdated_must_collect' => "A past day's sales are collected at once, never saved unpaid.",
        'empty_lines' => 'The operation cannot be completed without any lines.',
        'invalid_line' => 'One of the lines is invalid — each line must reference exactly one item or service.',
        'invalid_quantity' => 'The quantity must be at least 1 on every line.',
        'beneficiary_required' => 'The beneficiary name is required.',
        'recipient_required' => 'The recipient name is required.',
        'item_unavailable' => 'One of the items is not available in this center or is inactive.',
        'no_price' => 'The service ":service" has no active price in this center.',
        'insufficient_stock' => 'Requested quantity of ":item" is not available in stock (available: :available).',
        'student_not_found' => 'The selected student does not exist.',
        'center_mismatch' => 'You may only perform sales operations for your own center.',
        'student_required' => '":service" is sold only to a registered student — select the student.',
    ],

    'notes' => [
        'team_allocation' => 'Team allocation — recipient: :recipient',
    ],
];
