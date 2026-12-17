<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Days a center is closed (a long holiday, say). The monthly subscriptions
 * running in it are lengthened by the closed days, to make them up to the
 * students.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('center_closures', function (Blueprint $table): void {
            $table->id();
            $table->string('reason', 255);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['starts_on', 'ends_on'], 'idx_center_closures_period');
        });

        Schema::create('center_closure_center', function (Blueprint $table): void {
            $table->foreignId('center_closure_id')->constrained('center_closures')->cascadeOnDelete();
            $table->foreignId('center_id')->constrained('centers')->cascadeOnDelete();

            $table->primary(['center_closure_id', 'center_id']);
            $table->index('center_id', 'idx_center_closure_center_center');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('center_closure_center');
        Schema::dropIfExists('center_closures');
    }
};
