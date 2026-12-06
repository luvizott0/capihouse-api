<?php

namespace Database\Seeders;

use App\Models\PantryCity;
use Illuminate\Database\Seeder;

class PantryCitySeeder extends Seeder
{
    public static function defaultCities(): array
    {
        return [
            ['name' => 'Jacarezinho', 'state' => 'PR'],
            ['name' => 'Curitiba', 'state' => 'PR'],
            ['name' => 'Santo Antônio da Platina', 'state' => 'PR'],
            ['name' => 'Ourinhos', 'state' => 'SP'],
        ];
    }

    public function run(): void
    {
        foreach (self::defaultCities() as $city) {
            $normalized = PantryCity::normalizeName($city['name']);
            PantryCity::updateOrCreate(
                [
                    'normalized_name' => $normalized,
                    'state' => strtoupper($city['state']),
                ],
                [
                    'name' => $city['name'],
                    'state' => strtoupper($city['state']),
                ]
            );
        }
    }
}
