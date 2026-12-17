<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A backdated shift records sales of a past day after the fact. Its
 * opened_at/closed_at and every invoice in it carry that day; the real
 * moment of entry stays in created_at/updated_at and the activity log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_shifts', function (Blueprint $table) {
            $table->boolean('is_backdated')->default(false)->after('status');
            $table->index(['center_id', 'status', 'is_backdated']);
        });
    }

    public function down(): void
    {
        Schema::table('cash_shifts', function (Blueprint $table) {
            $table->dropIndex(['center_id', 'status', 'is_backdated']);
            $table->dropColumn('is_backdated');
        });
    }
};
