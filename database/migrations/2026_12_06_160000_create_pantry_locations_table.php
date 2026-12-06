<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pantry_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained('pantry_households')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('normalized_name', 80);
            $table->boolean('is_default')->default(false);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['household_id', 'normalized_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pantry_locations');
    }
};
