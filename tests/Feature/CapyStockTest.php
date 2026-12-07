<?php

namespace Tests\Feature;

use App\Enums\UserStatuses;
use App\Models\PantryCategory;
use App\Models\PantryProduct;
use App\Models\PantryStore;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CapyStockTest extends TestCase
{
    use RefreshDatabase;

    private function createApprovedUser(string $name, string $username): User
    {
        return User::factory()->create([
            'name' => $name,
            'username' => $username,
            'status' => UserStatuses::APPROVED,
        ]);
    }

    public function test_dashboard_auto_creates_household_and_seeds_categories(): void
    {
        $user = $this->createApprovedUser('Calebe Silva', 'calebe');
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/capystock/dashboard');

        $response->assertOk()
            ->assertJsonPath('household.name', 'Casa de Calebe')
            ->assertJsonPath('low_stock_count', 0)
            ->assertJsonPath('shopping_pending_count', 0);

        $this->assertGreaterThanOrEqual(10, PantryCategory::count());
    }

    public function test_weighted_purchase_stores_price_per_kg_and_converts_to_units_for_produce(): void
    {
        $user = $this->createApprovedUser('Calebe Silva', 'calebe');
        Sanctum::actingAs($user);

        $this->getJson('/api/capystock/categories')->assertOk();
        $hortifruti = PantryCategory::where('slug', 'hortifruti')->firstOrFail();

        $productRes = $this->postJson('/api/capystock/products', [
            'name' => 'Tomate Italiano',
            'category_id' => $hortifruti->id,
            'pricing_mode' => 'weight',
            'default_stock_unit' => 'un',
        ])->assertCreated();

        $productId = $productRes->json('product.id');

        $storeRes = $this->postJson('/api/capystock/stores', [
            'name' => 'Sacolão Central',
            'type' => 'hortifruti',
            'city' => 'Sorocaba',
            'state' => 'SP',
        ])->assertCreated();

        // Compra 400g de tomate a R$ 8,90/kg = R$ 3,56 -> entra no estoque como 5 unidades (~80g/un)
        $purchaseRes = $this->postJson('/api/capystock/purchases', [
            'store_id' => $storeRes->json('store.id'),
            'items' => [
                [
                    'product_id' => $productId,
                    'pricing_mode' => 'weight',
                    'purchased_weight_grams' => 400,
                    'price_per_kg' => 8.90,
                    'stock_unit' => 'un',
                    'stock_quantity_added' => 5,
                ],
            ],
        ])->assertCreated();

        $purchaseRes->assertJsonPath('purchase.total_amount', 3.56)
            ->assertJsonPath('purchase.items.0.price_per_kg', 8.9)
            ->assertJsonPath('purchase.items.0.purchased_weight_grams', 400)
            ->assertJsonPath('purchase.items.0.stock_quantity_added', 5)
            ->assertJsonPath('purchase.items.0.stock_unit', 'un')
            ->assertJsonPath('purchase.items.0.portion_size_grams', 80);

        $itemsRes = $this->getJson('/api/capystock/items')->assertOk();
        $itemsRes->assertJsonPath('items.0.current_quantity', 5)
            ->assertJsonPath('items.0.stock_unit', 'un');
    }

    public function test_weighted_meat_purchase_auto_splits_into_portions(): void
    {
        $user = $this->createApprovedUser('Calebe Silva', 'calebe');
        Sanctum::actingAs($user);

        $this->getJson('/api/capystock/categories')->assertOk();
        $carnes = PantryCategory::where('slug', 'carnes-aves')->firstOrFail();

        $productId = $this->postJson('/api/capystock/products', [
            'name' => 'Patinho Moído',
            'category_id' => $carnes->id,
            'pricing_mode' => 'weight',
            'default_stock_unit' => 'porção',
            'default_portion_grams' => 300,
        ])->assertCreated()->json('product.id');

        // 900g a R$ 39,90/kg = R$ 35,91 -> fracionado em porções de 300g = 3 porções!
        $purchaseRes = $this->postJson('/api/capystock/purchases', [
            'items' => [
                [
                    'product_id' => $productId,
                    'pricing_mode' => 'weight',
                    'purchased_weight_grams' => 900,
                    'price_per_kg' => 39.90,
                    'stock_unit' => 'porção',
                    'portion_size_grams' => 300,
                ],
            ],
        ])->assertCreated();

        $purchaseRes->assertJsonPath('purchase.total_amount', 35.91)
            ->assertJsonPath('purchase.items.0.stock_quantity_added', 3)
            ->assertJsonPath('purchase.items.0.stock_unit', 'porção')
            ->assertJsonPath('purchase.items.0.portion_size_grams', 300);

        $itemId = $purchaseRes->json('purchase.items.0.pantry_item_id');

        // Dá baixa de 1 porção -> restam 2 porções
        $this->postJson("/api/capystock/items/{$itemId}/consume", [
            'amount' => 1,
        ])->assertOk()->assertJsonPath('item.current_quantity', 2);
    }

    public function test_shared_household_invite_and_accept_for_couples(): void
    {
        $calebe = $this->createApprovedUser('Calebe', 'calebe');
        $partner = $this->createApprovedUser('Ana', 'ana');

        Sanctum::actingAs($calebe);
        $this->getJson('/api/capystock/household')->assertOk();
        $this->putJson('/api/capystock/household', [
            'name' => 'Casa Calebe & Ana',
            'city' => 'Sorocaba',
            'state' => 'SP',
        ])->assertOk()->assertJsonPath('household.city', 'Sorocaba');

        // Calebe cadastra Café Torrado no estoque
        $coffeeId = $this->postJson('/api/capystock/products', [
            'name' => 'Café Torrado',
            'pricing_mode' => 'unit',
        ])->assertCreated()->json('product.id');

        $this->postJson('/api/capystock/items', [
            'product_id' => $coffeeId,
            'current_quantity' => 2,
        ])->assertCreated();

        // Calebe convida Ana
        $inviteId = $this->postJson('/api/capystock/household/invite', [
            'user_id' => $partner->id,
        ])->assertCreated()->json('invite.id');

        // Ana aceita convite e passa a ver exatamente o mesmo estoque
        Sanctum::actingAs($partner);
        $this->postJson("/api/capystock/household/invites/{$inviteId}/respond", [
            'action' => 'accept',
        ])->assertOk()->assertJsonPath('invite.status', 'accepted');

        $this->getJson('/api/capystock/items')
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.product.name', 'Café Torrado');
    }

    public function test_regional_price_priority_shows_home_city_first_and_allows_other_cities(): void
    {
        $calebe = $this->createApprovedUser('Calebe', 'calebe');
        $friendCampinas = $this->createApprovedUser('Lucas', 'lucas');
        $friendSorocaba = $this->createApprovedUser('Mariana', 'mariana');

        // Calebe mora em Sorocaba
        Sanctum::actingAs($calebe);
        $this->getJson('/api/capystock/household')->assertOk();
        $this->putJson('/api/capystock/household', [
            'city' => 'Sorocaba',
            'state' => 'SP',
        ])->assertOk();

        $milkId = $this->postJson('/api/capystock/products', [
            'name' => 'Leite Integral 1L',
            'pricing_mode' => 'unit',
        ])->assertCreated()->json('product.id');

        // Amigo em Campinas registra compra mais barata lá (R$ 4,50)
        Sanctum::actingAs($friendCampinas);
        $campinasStore = PantryStore::create([
            'name' => 'Atacadão Campinas',
            'type' => 'atacarejo',
            'city' => 'Campinas',
            'state' => 'SP',
            'created_by_user_id' => $friendCampinas->id,
        ]);
        $this->postJson('/api/capystock/purchases', [
            'store_id' => $campinasStore->id,
            'items' => [
                ['product_id' => $milkId, 'quantity' => 6, 'unit_price' => 4.50],
            ],
        ])->assertCreated();

        // Amiga em Sorocaba registra compra local (R$ 5,20)
        Sanctum::actingAs($friendSorocaba);
        $sorocabaStore = PantryStore::create([
            'name' => 'Confiança Sorocaba',
            'type' => 'mercado',
            'city' => 'Sorocaba',
            'state' => 'SP',
            'created_by_user_id' => $friendSorocaba->id,
        ]);
        $this->postJson('/api/capystock/purchases', [
            'store_id' => $sorocabaStore->id,
            'items' => [
                ['product_id' => $milkId, 'quantity' => 4, 'unit_price' => 5.20],
            ],
        ])->assertCreated();

        // Calebe consulta preços no modo padrão ('local') -> prioriza Sorocaba (R$ 5,20) e informa que há 1 registro em outra cidade
        Sanctum::actingAs($calebe);
        $this->getJson("/api/capystock/prices/products/{$milkId}?region_mode=local")
            ->assertOk()
            ->assertJsonPath('avg_price', 5.2)
            ->assertJsonPath('is_local_fallback', false)
            ->assertJsonPath('local_reports_count', 1)
            ->assertJsonPath('other_cities_reports_count', 1)
            ->assertJsonCount(1, 'stores')
            ->assertJsonPath('stores.0.city', 'Sorocaba');

        // Calebe consulta preços especificamente de Campinas -> vê R$ 4,50
        $this->getJson("/api/capystock/prices/products/{$milkId}?region_mode=city&city=Campinas")
            ->assertOk()
            ->assertJsonPath('avg_price', 4.5)
            ->assertJsonPath('stores.0.city', 'Campinas');

        // Calebe consulta todas as cidades -> vê Sorocaba primeiro (is_local=true) e Campinas também
        $this->getJson("/api/capystock/prices/products/{$milkId}?region_mode=all")
            ->assertOk()
            ->assertJsonCount(2, 'stores')
            ->assertJsonPath('stores.0.is_local', true);
    }

    public function test_shopping_list_checkout_replenishes_stock_and_clears_checked_items(): void
    {
        $user = $this->createApprovedUser('Calebe', 'calebe');
        Sanctum::actingAs($user);

        $product = PantryProduct::create([
            'name' => 'Arroz Tipo 1 5kg',
            'pricing_mode' => 'unit',
            'default_stock_unit' => 'pct',
            'created_by_user_id' => $user->id,
        ]);

        $shoppingItemId = $this->postJson('/api/capystock/shopping-list', [
            'product_id' => $product->id,
            'quantity' => 2,
            'unit' => 'pct',
        ])->assertCreated()->json('item.id');

        $this->patchJson("/api/capystock/shopping-list/{$shoppingItemId}", [
            'is_checked' => true,
        ])->assertOk();

        $this->postJson('/api/capystock/shopping-list/checkout', [
            'items' => [
                [
                    'shopping_item_id' => $shoppingItemId,
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_price' => 27.90,
                    'stock_unit' => 'pct',
                ],
            ],
        ])->assertCreated()->assertJsonPath('purchase.total_amount', 55.8);

        $this->getJson('/api/capystock/shopping-list')
            ->assertOk()
            ->assertJsonPath('pending_count', 0)
            ->assertJsonCount(0, 'items');

        $this->getJson('/api/capystock/items')
            ->assertOk()
            ->assertJsonPath('items.0.current_quantity', 2);
    }

    public function test_low_stock_command_generates_alerts(): void
    {
        $user = $this->createApprovedUser('Calebe', 'calebe');
        Sanctum::actingAs($user);

        $productId = $this->postJson('/api/capystock/products', [
            'name' => 'Café Torrado',
            'pricing_mode' => 'unit',
        ])->assertCreated()->json('product.id');

        $this->postJson('/api/capystock/items', [
            'product_id' => $productId,
            'current_quantity' => 0,
            'min_quantity' => 1,
        ])->assertCreated();

        $this->artisan('capystock:check-low-stock')
            ->assertSuccessful();

        $this->getJson('/api/capystock/alerts')
            ->assertOk()
            ->assertJsonPath('unread_count', 1);
    }

    public function test_default_cities_are_pre_seeded(): void
    {
        $user = $this->createApprovedUser('Calebe', 'calebe');
        Sanctum::actingAs($user);

        $res = $this->getJson('/api/capystock/cities')->assertOk();
        $labels = collect($res->json('cities'))->pluck('label')->all();

        $this->assertContains('Jacarezinho - PR', $labels);
        $this->assertContains('Curitiba - PR', $labels);
        $this->assertContains('Santo Antônio da Platina - PR', $labels);
        $this->assertContains('Ourinhos - SP', $labels);
    }

    public function test_product_deduplication_allows_different_sizes_and_merges_brand_variants(): void
    {
        $user = $this->createApprovedUser('Calebe', 'calebe');
        Sanctum::actingAs($user);

        // Cria Café 500g marca Pilão
        $first = $this->postJson('/api/capystock/products', [
            'name' => 'Café Torrado',
            'brand' => 'Pilão',
            'package_size' => 500,
            'package_unit' => 'g',
        ])->assertCreated();

        $firstId = $first->json('product.id');

        // Tenta criar outro Café 500g marca Melitta -> NÃO duplica! Adiciona Melitta como variante
        $second = $this->postJson('/api/capystock/products', [
            'name' => 'Café Torrado 500g',
            'brand' => 'Melitta',
        ])->assertOk();

        $second->assertJsonPath('existed', true)
            ->assertJsonPath('product.id', $firstId);

        $this->assertEquals(['Pilão', 'Melitta'], $second->json('product.known_brands'));

        // Cria Café 1kg -> É permitido como produto distinto!
        $oneKg = $this->postJson('/api/capystock/products', [
            'name' => 'Café Torrado',
            'brand' => 'Pilão',
            'package_size' => 1,
            'package_unit' => 'kg',
        ])->assertCreated();

        $this->assertNotEquals($firstId, $oneKg->json('product.id'));
        $oneKg->assertJsonPath('product.package_label', '1kg');

        // Tenta criar Café 1000g -> deduplica com Café 1kg!
        $thousandG = $this->postJson('/api/capystock/products', [
            'name' => 'Café Torrado 1000g',
            'brand' => '3 Corações',
        ])->assertOk();

        $thousandG->assertJsonPath('existed', true)
            ->assertJsonPath('product.id', $oneKg->json('product.id'));
    }

    public function test_custom_storage_locations_are_per_household_and_shared_between_members(): void
    {
        $calebe = $this->createApprovedUser('Calebe', 'calebe');
        $partner = $this->createApprovedUser('Ana', 'ana');

        Sanctum::actingAs($calebe);

        // Por padrão, apenas Despensa e Geladeira existem (sem "Outros")
        $initial = $this->getJson('/api/capystock/locations')->assertOk();
        $initialNames = collect($initial->json('locations'))->pluck('name')->all();
        $this->assertEqualsCanonicalizing(['Despensa', 'Geladeira'], $initialNames);

        // Calebe cria um local customizado "Freezer"
        $created = $this->postJson('/api/capystock/locations', [
            'name' => 'Freezer',
        ])->assertCreated();
        $freezerId = $created->json('location.id');

        // Convida Ana e ela aceita -> Ana vê automaticamente o local "Freezer" da casa compartilhada
        $inviteId = $this->postJson('/api/capystock/household/invite', [
            'user_id' => $partner->id,
        ])->assertCreated()->json('invite.id');

        Sanctum::actingAs($partner);
        $this->postJson("/api/capystock/household/invites/{$inviteId}/respond", [
            'action' => 'accept',
        ])->assertOk();

        $partnerLocations = $this->getJson('/api/capystock/locations')->assertOk();
        $partnerNames = collect($partnerLocations->json('locations'))->pluck('name')->all();
        $this->assertContains('Freezer', $partnerNames);
        $this->assertNotContains('Outros', $partnerNames);

        // Não permite deletar local padrão (Despensa)
        $despensaId = collect($partnerLocations->json('locations'))->firstWhere('name', 'Despensa')['id'];
        $this->deleteJson("/api/capystock/locations/{$despensaId}")->assertStatus(422);

        // Permite deletar local customizado (Freezer)
        $this->deleteJson("/api/capystock/locations/{$freezerId}")->assertOk();
    }

    public function test_receipt_parse_matches_shopping_list_with_laya_ai_and_extracts_extra_items(): void
    {
        $user = $this->createApprovedUser('Calebe', 'calebe');
        Sanctum::actingAs($user);

        config()->set('services.laya.enabled', true);
        config()->set('services.laya.url', 'http://laya.test');
        config()->set('services.capystock_ocr.url', 'http://ocr.test');

        // Cadastra Café Torrado 500g e Leite na lista de compras do usuário
        $coffeeId = $this->postJson('/api/capystock/products', [
            'name' => 'Café Torrado',
            'package_size' => 500,
            'package_unit' => 'g',
        ])->assertCreated()->json('product.id');

        $milkId = $this->postJson('/api/capystock/products', [
            'name' => 'Leite Integral 1L',
        ])->assertCreated()->json('product.id');

        $coffeeShoppingId = $this->postJson('/api/capystock/shopping-list', [
            'product_id' => $coffeeId,
            'quantity' => 1,
        ])->assertCreated()->json('item.id');

        $this->postJson('/api/capystock/shopping-list', [
            'product_id' => $milkId,
            'quantity' => 2,
        ])->assertCreated();

        // Mock do microserviço OCR + serviço compartilhado Laya AI (/v1/systemone)
        Http::fake([
            'http://ocr.test/parse' => Http::response([
                'source' => 'ocr',
                'store_name' => 'Supermercado Molinis',
                'city' => 'Jacarezinho',
                'state' => 'PR',
                'purchased_at' => '2026-12-06',
                'total_amount' => 22.46,
                'items' => [
                    [
                        'raw_name' => '001 CAF TOR MO PILAO 500G',
                        'clean_name' => 'Café Torrado Moído Pilao',
                        'package_size' => 500,
                        'package_unit' => 'g',
                        'pricing_mode' => 'unit',
                        'quantity' => 1,
                        'unit' => 'un',
                        'unit_price' => 18.90,
                        'total_price' => 18.90,
                    ],
                    [
                        'raw_name' => '002 TOMATE ITAL KG',
                        'clean_name' => 'Tomate Italiano',
                        'package_size' => null,
                        'package_unit' => null,
                        'pricing_mode' => 'weight',
                        'quantity' => 0.4,
                        'unit' => 'kg',
                        'unit_price' => 8.90,
                        'total_price' => 3.56,
                        'purchased_weight_grams' => 400,
                        'price_per_kg' => 8.90,
                    ],
                ],
            ], 200),
            'http://laya.test/v1/systemone' => function ($request) use ($coffeeShoppingId) {
                $state = (string) ($request->data()['state'] ?? '');
                $questions = $request->data()['questions'] ?? [];
                $criteria = $questions['selection']['criteria'] ?? [];

                // Match da lista para Café
                if (isset($criteria['item_'.$coffeeShoppingId]) && str_contains($state, 'Café')) {
                    return Http::response([
                        'answers' => [
                            'selection' => ['choice' => 'item_'.$coffeeShoppingId, 'confidence' => 0.96],
                        ],
                    ], 200);
                }

                // Classificação de categoria para Tomate
                if (isset($criteria['hortifruti']) && str_contains($state, 'Tomate')) {
                    return Http::response([
                        'answers' => [
                            'selection' => ['choice' => 'hortifruti', 'confidence' => 0.95],
                        ],
                    ], 200);
                }

                return Http::response([
                    'answers' => [
                        'selection' => ['choice' => 'none', 'confidence' => 0.90],
                    ],
                ], 200);
            },
        ]);

        $res = $this->postJson('/api/capystock/receipts/parse', [
            'raw_text' => 'dummy',
        ])->assertOk();

        $res->assertJsonPath('laya_used', true)
            ->assertJsonPath('store.detected_name', 'Supermercado Molinis')
            ->assertJsonCount(1, 'matched_shopping_items')
            ->assertJsonPath('matched_shopping_items.0.shopping_item_id', $coffeeShoppingId)
            ->assertJsonPath('matched_shopping_items.0.total_price', 18.9)
            ->assertJsonCount(1, 'extra_items')
            ->assertJsonPath('extra_items.0.clean_name', 'Tomate Italiano')
            ->assertJsonPath('extra_items.0.category_name', 'Hortifruti')
            ->assertJsonPath('extra_items.0.purchased_weight_grams', 400)
            ->assertJsonCount(1, 'unmatched_shopping_items');

        // Confirma checkout enviando item casado + item extra novo (auto-criado)
        $this->postJson('/api/capystock/shopping-list/checkout', [
            'shopping_item_ids' => [$coffeeShoppingId],
            'items' => [
                [
                    'shopping_item_id' => $coffeeShoppingId,
                    'product_id' => $coffeeId,
                    'brand' => 'Pilão',
                    'pricing_mode' => 'unit',
                    'quantity' => 1,
                    'unit_price' => 18.90,
                    'total_price' => 18.90,
                    'stock_unit' => 'un',
                ],
                [
                    'new_product' => [
                        'name' => 'Tomate Italiano',
                        'category_id' => $res->json('extra_items.0.category_id'),
                        'pricing_mode' => 'weight',
                    ],
                    'pricing_mode' => 'weight',
                    'purchased_weight_grams' => 400,
                    'price_per_kg' => 8.90,
                    'total_price' => 3.56,
                    'stock_unit' => 'un',
                    'stock_quantity_added' => 5,
                ],
            ],
        ])->assertCreated()->assertJsonPath('purchase.total_amount', 22.46);

        // Café saiu da lista; Leite (não estava na nota) permanece na lista!
        $this->getJson('/api/capystock/shopping-list')
            ->assertOk()
            ->assertJsonPath('pending_count', 1);

        // Ambos entraram no estoque!
        $this->getJson('/api/capystock/items')
            ->assertOk()
            ->assertJsonCount(2, 'items');
    }

    public function test_can_edit_product_and_store_after_creation(): void
    {
        $user = $this->createApprovedUser('Calebe', 'calebe');
        Sanctum::actingAs($user);

        $productId = $this->postJson('/api/capystock/products', [
            'name' => 'CAF TOR ERRADO',
            'pricing_mode' => 'unit',
        ])->assertCreated()->json('product.id');

        $this->putJson("/api/capystock/products/{$productId}", [
            'name' => 'Café Torrado',
            'package_size' => 500,
            'package_unit' => 'g',
            'brand' => 'Pilão',
        ])->assertOk()
            ->assertJsonPath('product.name', 'Café Torrado')
            ->assertJsonPath('product.package_label', '500g');

        $storeId = $this->postJson('/api/capystock/stores', [
            'name' => 'MERCD ERRADO LTDA',
            'type' => 'mercado',
            'city' => 'Jacarezinho',
            'state' => 'PR',
        ])->assertCreated()->json('store.id');

        $this->putJson("/api/capystock/stores/{$storeId}", [
            'name' => 'Supermercado Molinis',
            'type' => 'atacarejo',
            'neighborhood' => 'Centro',
            'city' => 'Jacarezinho',
            'state' => 'PR',
        ])->assertOk()
            ->assertJsonPath('store.name', 'Supermercado Molinis')
            ->assertJsonPath('store.type', 'atacarejo')
            ->assertJsonPath('store.neighborhood', 'Centro');

        $this->deleteJson("/api/capystock/stores/{$storeId}")->assertOk();
    }
}
