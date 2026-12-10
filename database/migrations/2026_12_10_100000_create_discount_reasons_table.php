<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Why a reduced daily entry pays the reduced price: one of the reasons the
 * general admin keeps in a list, or "other" (no reason) with a note
 * written by the staff.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discount_reasons', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        DB::table('discount_reasons')->insert(array_map(
            fn (string $name): array => ['name' => $name, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['دعم الشبيبة المسيحية', 'دعم من المركز', 'طلاب ملتزمين'],
        ));

        Schema::table('student_entries', function (Blueprint $table): void {
            $table->foreignId('discount_reason_id')->nullable()->constrained('discount_reasons')->restrictOnDelete();
            $table->string('discount_note', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('student_entries', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('discount_reason_id');
            $table->dropColumn('discount_note');
        });

        Schema::dropIfExists('discount_reasons');
    }
};
