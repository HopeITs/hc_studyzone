<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A closed shift stays closed, but a general admin may correct a counted
 * cash typed wrong (e.g. in the old pound). The first number typed is kept
 * in original_counted_cash; the last correction's reason, author and time
 * sit beside it, and every change is also in the activity log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_shifts', function (Blueprint $table) {
            $table->integer('original_counted_cash')->nullable()->after('counted_cash');
            $table->text('correction_note')->nullable()->after('closing_note');
            $table->foreignId('corrected_by')->nullable()->after('correction_note')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('corrected_at')->nullable()->after('corrected_by');
        });
    }

    public function down(): void
    {
        Schema::table('cash_shifts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('corrected_by');
            $table->dropColumn(['original_counted_cash', 'correction_note', 'corrected_at']);
        });
    }
};
