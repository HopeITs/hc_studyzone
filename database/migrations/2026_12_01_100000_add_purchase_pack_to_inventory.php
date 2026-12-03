<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An item is bought in one unit (a box of 30) and sold/stocked in a smaller
 * one (a piece). Stock stays in the item's own `unit`; the purchase pack is
 * only a conversion used when recording a purchase.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            // null = bought in the same unit it is sold in
            $table->string('purchase_unit')->nullable()->after('unit');
            // how many `unit` are in one `purchase_unit` (1 when there is no pack)
            $table->unsignedInteger('units_per_purchase')->default(1)->after('purchase_unit');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            // Snapshot of how a purchase was entered (2 boxes × 30), so the
            // history stays readable if the item's pack size changes later.
            $table->unsignedInteger('pack_quantity')->nullable()->after('quantity');
            $table->unsignedInteger('units_per_pack')->nullable()->after('pack_quantity');
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropColumn(['pack_quantity', 'units_per_pack']);
        });

        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropColumn(['purchase_unit', 'units_per_purchase']);
        });
    }
};
