<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A monthly subscription registered for a student by hand: the amount paid
 * and the period it covers. It is paid in one center (which gets the income)
 * and covers the student's monthly visits in every center of that city.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('student_id')->constrained('students')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('center_id')->constrained('centers');
            $table->unsignedInteger('amount');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['student_id', 'starts_on'], 'idx_student_subscriptions_student');
            $table->index(['center_id', 'starts_on'], 'idx_student_subscriptions_center');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_subscriptions');
    }
};
