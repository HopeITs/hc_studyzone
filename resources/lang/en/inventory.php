<?php

return [
    'item' => 'Item',
    'items' => 'Buffet Inventory',

    'fields' => [
        'service' => 'Sold as a service (optional)',
        'name' => 'Item Name',
        'category' => 'Category',
        'unit' => 'Unit',
        'purchase_cost' => 'Purchase Cost',
        'sale_price' => 'Sale Price',
        'min_stock_threshold' => 'Minimum Stock Threshold',
        'supplier' => 'Supplier',
        'last_purchase_date' => 'Last Purchase Date',
        'is_active' => 'Active',
        'center' => 'Center',
        'current_stock' => 'Current Stock',
        'created_at' => 'Date',
        'type' => 'Movement Type',
        'quantity' => 'Quantity',
        'counted_quantity' => 'Actual Counted Quantity',
        'total_cost' => 'Total Cost',
        'cost' => 'Cost',
        'user' => 'User',
        'invoice' => 'Invoice',
        'note' => 'Note',
        'sale_unit' => 'Sale & stock unit',
        'purchase_unit' => 'Purchase unit',
        'units_per_purchase' => 'How many :unit in each :pack?',
        'purchase_cost_per' => 'Purchase cost (per :unit)',
        'sale_price_per' => 'Sale price (per :unit)',
        'min_stock_threshold_in' => 'Minimum stock (:unit)',
        'buy_by' => 'Bought by',
        'quantity_in' => 'Quantity (:unit)',
        'price_mode' => 'Amount to enter',
        'price_each' => 'Price per :unit',
    ],

    'sections' => [
        'units' => 'Units & packaging',
        'units_hint' => 'If the item is bought in a box or carton and sold by the piece, pick the purchase unit and enter how many pieces it holds.',
        'prices' => 'Prices & minimum stock',
        'opening' => 'Bought now (optional)',
        'opening_hint' => 'If you are buying this item now, enter the quantity and amount so it is added to stock when the item is saved. Leave this section empty if nothing has been bought yet.',
    ],

    'summary' => [
        'units' => '= :count :unit',
        'pack_price' => ':pack price: :price',
        'unit_cost' => ':unit cost ≈ :price',
        'total' => 'total: :total',
    ],

    'validation' => [
        'name_taken' => 'The item ":name" already exists in this center. To add stock, use "Add Purchase" on the existing item.',
        'name_taken_inactive' => 'The item ":name" already exists in this center but is inactive. Activate it from its edit page instead of adding it again.',
        'service_taken' => 'This service is already linked to another item in the same center.',
        'invalid_units_per_pack' => 'Units per purchase pack must be 1 or more',
        'invalid_category' => 'The category ":name" is not on the list. Pick one from the dropdown.',
    ],

    'units' => [
        'piece' => 'Piece',
        'box' => 'Box',
        'kg' => 'Kilogram',
        'ream' => 'Ream',
        'meter' => 'Meter',
        'carton' => 'Carton',
        'pack' => 'Pack',
        'bag' => 'Bag',
        'bottle' => 'Bottle',
        'sheet' => 'Sheet',
        'gram' => 'Gram',
        'liter' => 'Liter',
    ],

    'movement_types' => [
        'purchase' => 'Purchase',
        'sale' => 'Sale',
        'adjustment' => 'Adjustment',
        'team_allocation' => 'Team Allocation',
    ],

    'movements' => [
        'title' => 'Stock Movements',
    ],

    'actions' => [
        'add_purchase' => 'Add Purchase',
        'adjustment' => 'Stock Count Adjustment',
        'export' => 'Export to Excel',
        'import' => 'Import from Excel',
    ],

    'import' => [
        'upload' => 'Upload Excel file',
        'download_template' => 'Download blank template',
        'heading' => 'Import items from Excel',
        'description' => 'Use the blank template: one row per item. The current quantity is recorded as opening stock. If any row has an error, nothing is saved.',
        'file' => 'Excel file (.xlsx)',
        'submit' => 'Import',
        'success' => ':count items imported successfully',
        'failed' => 'Nothing was saved — fix these errors in the file and upload it again',
        'more_errors' => 'and :count more errors',
        'unreadable' => 'The file could not be read — make sure it is the items template with unchanged headers.',
        'wrong_template' => 'This is not the items template — download the correct one with the template button.',
    ],

    'filters' => [
        'all' => 'All',
        'active' => 'Active',
        'inactive' => 'Inactive',
        'category' => 'Category',
        'unit' => 'Unit',
        'stock_status' => 'Stock Status',
        'below_threshold' => 'Below threshold',
        'in_stock' => 'In stock',
        'out_of_stock' => 'Out of stock',
    ],

    'helpers' => [
        'service' => 'For stationery defined as a service: pick the service so every sale of it takes this item from the stock. The price stays the service price.',
        'old_currency' => 'In new SYP — old currency value = value × 100',
        'same_as_sale_unit' => 'Same as sale unit',
        'pack_summary' => 'One :pack = :count :unit',
        'no_pack_summary' => 'Bought and sold by the :unit',
        'stock_in_sale_unit' => 'Stock, sales and stock counts are always in the sale unit.',
        'pack_short' => ':pack (:count :unit)',
        'pack_cost' => ':pack cost ≈ :cost',
        'units_per_pack_once' => 'If this delivery holds a different count, change it here — the item itself is not changed',
        'counted_quantity' => 'Enter the actual quantity counted during the stock take; the system records an adjustment movement for the difference automatically',
    ],

    'messages' => [
        'purchase_recorded' => 'Purchase recorded successfully',
        'adjustment_recorded' => 'Adjustment recorded successfully',
        'adjustment_no_difference' => 'No difference between the entered quantity and the current stock — no movement was recorded',
    ],
];
