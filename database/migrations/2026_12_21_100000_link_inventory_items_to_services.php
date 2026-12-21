<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stationery is sold as a service (white A4 paper) but counted in the stock.
 * A stock item may name the service that sells it in its center, and every
 * sold line remembers the item it was taken from, so cancelling returns that
 * item even if the link changes later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->unique(['service_id', 'center_id']);
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            $table->foreignId('stock_item_id')->nullable()->constrained('inventory_items')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_item_id');
        });

        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropForeign(['service_id']);
            $table->dropUnique(['service_id', 'center_id']);
            $table->dropColumn('service_id');
        });
    }
};
