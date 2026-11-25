<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('center_rooms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('center_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->unsignedSmallInteger('seat_capacity');
            $table->boolean('is_rest_area')->default(false);
            $table->timestamps();
            $table->unique(['center_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('center_rooms');
    }
};
