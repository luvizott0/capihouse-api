<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pantry_cities', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('normalized_name', 140)->index();
            $table->string('state', 2)->index();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['normalized_name', 'state']);
        });

        Schema::table('pantry_products', function (Blueprint $table) {
            $table->json('known_brands')->nullable()->after('brand');
        });

        Schema::table('pantry_purchase_items', function (Blueprint $table) {
            $table->string('brand', 100)->nullable()->after('product_id');
        });
    }

    public function down(): void
    {
        Schema::table('pantry_purchase_items', function (Blueprint $table) {
            $table->dropColumn('brand');
        });

        Schema::table('pantry_products', function (Blueprint $table) {
            $table->dropColumn('known_brands');
        });

        Schema::dropIfExists('pantry_cities');
    }
};
