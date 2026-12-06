<?php

namespace Database\Seeders;

use App\Models\PantryCategory;
use Illuminate\Database\Seeder;

class PantryCategorySeeder extends Seeder
{
    public static function defaultCategories(): array
    {
        return [
            ['name' => 'Mercearia', 'slug' => 'mercearia', 'icon' => 'coffee', 'default_location' => 'Despensa', 'default_pricing_mode' => 'unit', 'sort_order' => 1],
            ['name' => 'Hortifruti', 'slug' => 'hortifruti', 'icon' => 'apple', 'default_location' => 'Geladeira', 'default_pricing_mode' => 'weight', 'sort_order' => 2],
            ['name' => 'Carnes & Aves', 'slug' => 'carnes-aves', 'icon' => 'beef', 'default_location' => 'Geladeira', 'default_pricing_mode' => 'weight', 'sort_order' => 3],
            ['name' => 'Laticínios & Frios', 'slug' => 'laticinios-frios', 'icon' => 'milk', 'default_location' => 'Geladeira', 'default_pricing_mode' => 'unit', 'sort_order' => 4],
            ['name' => 'Bebidas', 'slug' => 'bebidas', 'icon' => 'cup-soda', 'default_location' => 'Geladeira', 'default_pricing_mode' => 'unit', 'sort_order' => 5],
            ['name' => 'Padaria', 'slug' => 'padaria', 'icon' => 'croissant', 'default_location' => 'Despensa', 'default_pricing_mode' => 'unit', 'sort_order' => 6],
            ['name' => 'Limpeza', 'slug' => 'limpeza', 'icon' => 'sparkles', 'default_location' => 'Despensa', 'default_pricing_mode' => 'unit', 'sort_order' => 7],
            ['name' => 'Higiene Pessoal', 'slug' => 'higiene-pessoal', 'icon' => 'bath', 'default_location' => 'Despensa', 'default_pricing_mode' => 'unit', 'sort_order' => 8],
            ['name' => 'Farmácia', 'slug' => 'farmacia', 'icon' => 'pill', 'default_location' => 'Despensa', 'default_pricing_mode' => 'unit', 'sort_order' => 9],
            ['name' => 'Pet', 'slug' => 'pet', 'icon' => 'paw-print', 'default_location' => 'Despensa', 'default_pricing_mode' => 'unit', 'sort_order' => 10],
            ['name' => 'Outros', 'slug' => 'outros', 'icon' => 'package', 'default_location' => 'Despensa', 'default_pricing_mode' => 'unit', 'sort_order' => 11],
        ];
    }

    public function run(): void
    {
        foreach (self::defaultCategories() as $category) {
            PantryCategory::updateOrCreate(
                ['slug' => $category['slug']],
                $category
            );
        }
    }
}
