<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pantry_households', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('city', 120)->nullable()->index();
            $table->string('state', 2)->nullable()->index();
            $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('pantry_household_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained('pantry_households')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 20)->default('member'); // owner | member
            $table->timestamp('joined_at')->useCurrent();
            $table->timestamps();

            $table->unique(['household_id', 'user_id']);
        });

        Schema::create('pantry_household_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained('pantry_households')->cascadeOnDelete();
            $table->foreignId('invited_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('invited_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 20)->default('pending'); // pending | accepted | declined
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['invited_user_id', 'status']);
        });

        Schema::create('pantry_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('slug', 80)->unique();
            $table->string('icon', 50)->default('package');
            $table->string('default_location', 60)->default('Despensa');
            $table->string('default_pricing_mode', 20)->default('unit'); // unit | weight
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('pantry_products', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160);
            $table->string('normalized_name', 180)->index();
            $table->string('brand', 100)->nullable();
            $table->foreignId('category_id')->nullable()->constrained('pantry_categories')->nullOnDelete();
            $table->string('barcode', 64)->nullable()->index();
            $table->string('pricing_mode', 20)->default('unit'); // unit | weight
            $table->string('default_stock_unit', 24)->default('un'); // un | porção | g | kg | ml | L | pct | cx
            $table->unsignedInteger('default_portion_grams')->nullable();
            $table->decimal('package_size', 10, 3)->nullable();
            $table->string('package_unit', 12)->nullable(); // g | kg | ml | L | un
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('pantry_stores', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140);
            $table->string('normalized_name', 160)->index();
            $table->string('type', 30)->default('mercado'); // mercado | atacarejo | farmacia | hortifruti | acougue | padaria | petshop | online | outro
            $table->string('neighborhood', 100)->nullable();
            $table->string('city', 120)->nullable()->index();
            $table->string('state', 2)->nullable()->index();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('pantry_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained('pantry_households')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('pantry_products')->cascadeOnDelete();
            $table->string('location', 60)->default('Despensa')->index();
            $table->string('stock_unit', 24)->default('un');
            $table->unsignedInteger('portion_size_grams')->nullable();
            $table->decimal('current_quantity', 10, 3)->default(0);
            $table->decimal('min_quantity', 10, 3)->default(1);
            $table->unsignedSmallInteger('alert_days_before')->default(3);
            $table->decimal('avg_duration_days', 8, 2)->nullable();
            $table->decimal('manual_duration_days', 8, 2)->nullable();
            $table->timestamp('estimated_empty_at')->nullable()->index();
            $table->timestamp('last_purchased_at')->nullable();
            $table->timestamp('last_consumed_at')->nullable();
            $table->timestamp('last_alerted_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['household_id', 'product_id']);
        });

        Schema::create('pantry_stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pantry_item_id')->constrained('pantry_items')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 24); // purchase | consume | finished | adjustment | expired
            $table->decimal('quantity_delta', 10, 3);
            $table->decimal('quantity_after', 10, 3);
            $table->string('notes', 255)->nullable();
            $table->timestamp('occurred_at')->useCurrent()->index();
            $table->timestamps();
        });

        Schema::create('pantry_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained('pantry_households')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('store_id')->nullable()->constrained('pantry_stores')->nullOnDelete();
            $table->timestamp('purchased_at')->useCurrent()->index();
            $table->decimal('total_amount', 10, 2)->default(0);
            $table->boolean('share_prices_with_community')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('pantry_purchase_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_id')->constrained('pantry_purchases')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('pantry_products')->cascadeOnDelete();
            $table->foreignId('pantry_item_id')->nullable()->constrained('pantry_items')->nullOnDelete();
            $table->string('pricing_mode', 20)->default('unit'); // unit | weight
            $table->unsignedInteger('purchased_weight_grams')->nullable();
            $table->decimal('price_per_kg', 10, 2)->nullable();
            $table->decimal('quantity', 10, 3)->default(1);
            $table->decimal('unit_price', 10, 2)->default(0);
            $table->decimal('total_price', 10, 2)->default(0);
            $table->decimal('normalized_price', 10, 2)->nullable();
            $table->string('normalized_unit', 12)->nullable(); // kg | L | un
            $table->decimal('stock_quantity_added', 10, 3)->default(0);
            $table->string('stock_unit', 24)->default('un');
            $table->unsignedInteger('portion_size_grams')->nullable();
            $table->timestamps();

            $table->index(['product_id', 'created_at']);
        });

        Schema::create('pantry_shopping_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained('pantry_households')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('pantry_products')->nullOnDelete();
            $table->foreignId('pantry_item_id')->nullable()->constrained('pantry_items')->nullOnDelete();
            $table->string('custom_name', 160)->nullable();
            $table->decimal('quantity', 10, 3)->default(1);
            $table->string('unit', 24)->default('un');
            $table->boolean('is_checked')->default(false);
            $table->foreignId('suggested_store_id')->nullable()->constrained('pantry_stores')->nullOnDelete();
            $table->decimal('estimated_unit_price', 10, 2)->nullable();
            $table->foreignId('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('pantry_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained('pantry_households')->cascadeOnDelete();
            $table->foreignId('pantry_item_id')->constrained('pantry_items')->cascadeOnDelete();
            $table->string('type', 30)->default('running_low'); // out_of_stock | running_low
            $table->string('title', 160);
            $table->text('message');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['household_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pantry_alerts');
        Schema::dropIfExists('pantry_shopping_items');
        Schema::dropIfExists('pantry_purchase_items');
        Schema::dropIfExists('pantry_purchases');
        Schema::dropIfExists('pantry_stock_movements');
        Schema::dropIfExists('pantry_items');
        Schema::dropIfExists('pantry_stores');
        Schema::dropIfExists('pantry_products');
        Schema::dropIfExists('pantry_categories');
        Schema::dropIfExists('pantry_household_invites');
        Schema::dropIfExists('pantry_household_members');
        Schema::dropIfExists('pantry_households');
    }
};
