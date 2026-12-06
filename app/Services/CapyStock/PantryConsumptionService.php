<?php

namespace App\Services\CapyStock;

use App\Models\PantryAlert;
use App\Models\PantryHousehold;
use App\Models\PantryItem;
use App\Models\PantryProduct;
use App\Models\PantryPurchase;
use App\Models\PantryPurchaseItem;
use App\Models\PantryStockMovement;
use App\Models\User;
use App\Notifications\GenericWebPushNotification;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PantryConsumptionService
{
    /**
     * Resolve valores da compra (suportando modo unitário e modo peso/balança com fracionamento em unidades ou porções).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function resolvePurchaseItemMath(array $payload, PantryProduct $product, ?PantryItem $existingItem = null): array
    {
        $pricingMode = $payload['pricing_mode'] ?? $product->pricing_mode ?? 'unit';
        $stockUnit = $payload['stock_unit']
            ?? $existingItem?->stock_unit
            ?? $product->default_stock_unit
            ?? ($pricingMode === 'weight' ? 'un' : 'un');

        $portionSizeGrams = isset($payload['portion_size_grams']) && $payload['portion_size_grams'] !== ''
            ? (int) $payload['portion_size_grams']
            : ($existingItem?->portion_size_grams ?? $product->default_portion_grams);

        if ($pricingMode === 'weight') {
            $weightGrams = isset($payload['purchased_weight_grams']) && $payload['purchased_weight_grams'] !== ''
                ? (int) round((float) $payload['purchased_weight_grams'])
                : null;
            $pricePerKg = isset($payload['price_per_kg']) && $payload['price_per_kg'] !== ''
                ? round((float) $payload['price_per_kg'], 2)
                : null;
            $totalPrice = isset($payload['total_price']) && $payload['total_price'] !== ''
                ? round((float) $payload['total_price'], 2)
                : null;

            // Deriva o 3º valor a partir de quaisquer 2 fornecidos
            if ($weightGrams && $pricePerKg !== null && $totalPrice === null) {
                $totalPrice = round(($weightGrams / 1000) * $pricePerKg, 2);
            } elseif ($weightGrams && $totalPrice !== null && $pricePerKg === null && $weightGrams > 0) {
                $pricePerKg = round($totalPrice / ($weightGrams / 1000), 2);
            } elseif ($pricePerKg && $totalPrice !== null && $weightGrams === null && $pricePerKg > 0) {
                $weightGrams = (int) round(($totalPrice / $pricePerKg) * 1000);
            }

            $weightGrams = max(1, $weightGrams ?? 1000);
            $pricePerKg = max(0, $pricePerKg ?? 0);
            $totalPrice = $totalPrice !== null ? max(0, $totalPrice) : round(($weightGrams / 1000) * $pricePerKg, 2);

            // Calcula quantidade a adicionar no estoque conforme forma de armazenamento (un, porção, g, kg)
            $stockQtyAdded = isset($payload['stock_quantity_added']) && $payload['stock_quantity_added'] !== ''
                ? round((float) $payload['stock_quantity_added'], 3)
                : null;

            if ($stockUnit === 'porção') {
                if ($stockQtyAdded === null && $portionSizeGrams && $portionSizeGrams > 0) {
                    $stockQtyAdded = round($weightGrams / $portionSizeGrams, 2);
                } elseif ($stockQtyAdded && $stockQtyAdded > 0 && ! $portionSizeGrams) {
                    $portionSizeGrams = (int) round($weightGrams / $stockQtyAdded);
                }
                $stockQtyAdded = max(0.1, $stockQtyAdded ?? 1);
            } elseif ($stockUnit === 'g') {
                $stockQtyAdded = $stockQtyAdded ?? (float) $weightGrams;
            } elseif ($stockUnit === 'kg') {
                $stockQtyAdded = $stockQtyAdded ?? round($weightGrams / 1000, 3);
            } else {
                // 'un' ou outro: ex. 5 tomates pesando 400g
                $stockQtyAdded = max(0.1, $stockQtyAdded ?? 1);
                if (! $portionSizeGrams && $stockQtyAdded > 0) {
                    $portionSizeGrams = (int) round($weightGrams / $stockQtyAdded);
                }
            }

            return [
                'pricing_mode' => 'weight',
                'purchased_weight_grams' => $weightGrams,
                'price_per_kg' => $pricePerKg,
                'quantity' => round($weightGrams / 1000, 3),
                'unit_price' => $pricePerKg,
                'total_price' => $totalPrice,
                'normalized_price' => $pricePerKg,
                'normalized_unit' => 'kg',
                'stock_quantity_added' => $stockQtyAdded,
                'stock_unit' => $stockUnit,
                'portion_size_grams' => $portionSizeGrams,
            ];
        }

        // Modo unitário / embalagem padrão
        $quantity = max(0.01, round((float) ($payload['quantity'] ?? 1), 3));
        $unitPrice = isset($payload['unit_price']) && $payload['unit_price'] !== ''
            ? round((float) $payload['unit_price'], 2)
            : null;
        $totalPrice = isset($payload['total_price']) && $payload['total_price'] !== ''
            ? round((float) $payload['total_price'], 2)
            : null;

        if ($unitPrice !== null && $totalPrice === null) {
            $totalPrice = round($quantity * $unitPrice, 2);
        } elseif ($totalPrice !== null && $unitPrice === null) {
            $unitPrice = round($totalPrice / $quantity, 2);
        }

        $unitPrice = max(0, $unitPrice ?? 0);
        $totalPrice = max(0, $totalPrice ?? round($quantity * $unitPrice, 2));

        $stockQtyAdded = isset($payload['stock_quantity_added']) && $payload['stock_quantity_added'] !== ''
            ? round((float) $payload['stock_quantity_added'], 3)
            : $quantity;

        // Preço normalizado (R$/kg ou R$/L se produto tiver peso/volume de embalagem, senão R$/un)
        $normalizedPrice = $unitPrice;
        $normalizedUnit = $stockUnit ?: 'un';

        if ($product->package_size && $product->package_size > 0 && $product->package_unit) {
            $pkgUnit = strtolower($product->package_unit);
            if ($pkgUnit === 'g') {
                $normalizedPrice = round($unitPrice / ($product->package_size / 1000), 2);
                $normalizedUnit = 'kg';
            } elseif ($pkgUnit === 'kg') {
                $normalizedPrice = round($unitPrice / $product->package_size, 2);
                $normalizedUnit = 'kg';
            } elseif ($pkgUnit === 'ml') {
                $normalizedPrice = round($unitPrice / ($product->package_size / 1000), 2);
                $normalizedUnit = 'L';
            } elseif ($pkgUnit === 'l') {
                $normalizedPrice = round($unitPrice / $product->package_size, 2);
                $normalizedUnit = 'L';
            }
        }

        return [
            'pricing_mode' => 'unit',
            'purchased_weight_grams' => null,
            'price_per_kg' => null,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'total_price' => $totalPrice,
            'normalized_price' => $normalizedPrice,
            'normalized_unit' => $normalizedUnit,
            'stock_quantity_added' => $stockQtyAdded,
            'stock_unit' => $stockUnit,
            'portion_size_grams' => $portionSizeGrams,
        ];
    }

    /**
     * Registra uma compra completa com múltiplos itens, atualiza estoque, movimentações e previsões.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordPurchase(PantryHousehold $household, User $user, array $data): PantryPurchase
    {
        return DB::transaction(function () use ($household, $user, $data) {
            $purchasedAt = ! empty($data['purchased_at'])
                ? Carbon::parse($data['purchased_at'])
                : now();

            $purchase = PantryPurchase::create([
                'household_id' => $household->id,
                'user_id' => $user->id,
                'store_id' => $data['store_id'] ?? null,
                'purchased_at' => $purchasedAt,
                'total_amount' => 0,
                'share_prices_with_community' => $data['share_prices_with_community'] ?? true,
                'notes' => $data['notes'] ?? null,
            ]);

            $runningTotal = 0.0;

            foreach ($data['items'] as $itemData) {
                $product = PantryProduct::with('category')->findOrFail($itemData['product_id']);

                $existingPantryItem = PantryItem::query()
                    ->where('household_id', $household->id)
                    ->where('product_id', $product->id)
                    ->first();

                $math = $this->resolvePurchaseItemMath($itemData, $product, $existingPantryItem);

                // Cria ou atualiza item no estoque da casa
                $addToStock = $itemData['add_to_stock'] ?? true;
                $pantryItem = $existingPantryItem;

                if ($addToStock) {
                    if (! $pantryItem) {
                        $pantryItem = PantryItem::create([
                            'household_id' => $household->id,
                            'product_id' => $product->id,
                            'location' => $itemData['location'] ?? $product->category?->default_location ?? 'Despensa',
                            'stock_unit' => $math['stock_unit'],
                            'portion_size_grams' => $math['portion_size_grams'],
                            'current_quantity' => 0,
                            'min_quantity' => $itemData['min_quantity'] ?? 1,
                            'alert_days_before' => $itemData['alert_days_before'] ?? 3,
                        ]);
                    } else {
                        $updates = [
                            'stock_unit' => $math['stock_unit'],
                        ];
                        if (! empty($math['portion_size_grams'])) {
                            $updates['portion_size_grams'] = $math['portion_size_grams'];
                        }
                        if (! empty($itemData['location'])) {
                            $updates['location'] = $itemData['location'];
                        }
                        $pantryItem->update($updates);
                    }

                    $newQty = round($pantryItem->current_quantity + $math['stock_quantity_added'], 3);
                    $pantryItem->update([
                        'current_quantity' => $newQty,
                        'last_purchased_at' => $purchasedAt,
                        'last_alerted_at' => null,
                    ]);

                    PantryStockMovement::create([
                        'pantry_item_id' => $pantryItem->id,
                        'user_id' => $user->id,
                        'type' => 'purchase',
                        'quantity_delta' => $math['stock_quantity_added'],
                        'quantity_after' => $newQty,
                        'notes' => $math['pricing_mode'] === 'weight'
                            ? sprintf('Compra: %dg (R$ %.2f/kg)', $math['purchased_weight_grams'], $math['price_per_kg'])
                            : 'Compra registrada',
                        'occurred_at' => $purchasedAt,
                    ]);

                    $this->recalculateDurationAndEstimate($pantryItem);
                }

                $brand = isset($itemData['brand']) ? (trim((string) $itemData['brand']) ?: null) : null;
                if ($brand) {
                    $product->addKnownBrand($brand);
                }

                PantryPurchaseItem::create([
                    'purchase_id' => $purchase->id,
                    'product_id' => $product->id,
                    'brand' => $brand,
                    'pantry_item_id' => $pantryItem?->id,
                    'pricing_mode' => $math['pricing_mode'],
                    'purchased_weight_grams' => $math['purchased_weight_grams'],
                    'price_per_kg' => $math['price_per_kg'],
                    'quantity' => $math['quantity'],
                    'unit_price' => $math['unit_price'],
                    'total_price' => $math['total_price'],
                    'normalized_price' => $math['normalized_price'],
                    'normalized_unit' => $math['normalized_unit'],
                    'stock_quantity_added' => $math['stock_quantity_added'],
                    'stock_unit' => $math['stock_unit'],
                    'portion_size_grams' => $math['portion_size_grams'],
                ]);

                $runningTotal += $math['total_price'];
            }

            $purchase->update([
                'total_amount' => round($runningTotal, 2),
            ]);

            return $purchase->fresh(['store', 'user:id,name,username,avatar_url', 'items.product.category', 'items.pantryItem']);
        });
    }

    /**
     * Dá baixa de consumo no estoque (ex: -1 tomate, -1 porção de carne, ou "Acabou").
     */
    public function recordConsumption(
        PantryItem $item,
        User $user,
        float $amount = 1.0,
        bool $markFinished = false,
        ?string $notes = null,
        ?Carbon $occurredAt = null
    ): PantryItem {
        return DB::transaction(function () use ($item, $user, $amount, $markFinished, $notes, $occurredAt) {
            $timestamp = $occurredAt ?? now();
            $delta = $markFinished ? $item->current_quantity : min($item->current_quantity, abs($amount));
            $newQty = max(0.0, round($item->current_quantity - $delta, 3));

            $item->update([
                'current_quantity' => $newQty,
                'last_consumed_at' => $timestamp,
            ]);

            if ($delta > 0 || $markFinished) {
                PantryStockMovement::create([
                    'pantry_item_id' => $item->id,
                    'user_id' => $user->id,
                    'type' => $markFinished || $newQty <= 0 ? 'finished' : 'consume',
                    'quantity_delta' => -1 * $delta,
                    'quantity_after' => $newQty,
                    'notes' => $notes,
                    'occurred_at' => $timestamp,
                ]);
            }

            $this->recalculateDurationAndEstimate($item);
            $this->maybeCreateImmediateAlert($item);

            return $item->fresh(['product.category']);
        });
    }

    /**
     * Recalcula a duração média por 1 unidade/porção e a data prevista de término do item.
     */
    public function recalculateDurationAndEstimate(PantryItem $item): PantryItem
    {
        $movements = PantryStockMovement::query()
            ->where('pantry_item_id', $item->id)
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get();

        $calculatedDaysPerUnit = null;

        // Estratégia 1: Taxa real de consumo (movimentações negativas ao longo do tempo)
        $consumeMovements = $movements->whereIn('type', ['consume', 'finished'])->values();
        if ($consumeMovements->count() >= 2) {
            $firstConsume = $consumeMovements->first();
            $lastConsume = $consumeMovements->last();
            $spanDays = max(0, $firstConsume->occurred_at->diffInSeconds($lastConsume->occurred_at) / 86400);

            if ($spanDays >= 0.5) {
                // Soma o consumo após o primeiro evento (intervalos reais entre consumos)
                $unitsConsumed = abs($consumeMovements->slice(1)->sum('quantity_delta'));
                if ($unitsConsumed > 0) {
                    $calculatedDaysPerUnit = $spanDays / $unitsConsumed;
                }
            }
        }

        // Estratégia 2: Ciclo entre compras (reposições) — média ponderada dando mais peso aos ciclos recentes
        if ($calculatedDaysPerUnit === null) {
            $purchaseMovements = $movements->where('type', 'purchase')->values();
            if ($purchaseMovements->count() >= 2) {
                $recentPurchases = $purchaseMovements->slice(-6)->values();
                $weightedSum = 0.0;
                $weightTotal = 0.0;

                for ($i = 1; $i < $recentPurchases->count(); $i++) {
                    $prev = $recentPurchases[$i - 1];
                    $curr = $recentPurchases[$i];
                    $daysBetween = $prev->occurred_at->diffInSeconds($curr->occurred_at) / 86400;
                    $prevQty = abs((float) $prev->quantity_delta);

                    if ($daysBetween >= 0.5 && $prevQty > 0) {
                        $daysPerUnit = $daysBetween / $prevQty;
                        $weight = $i; // ciclos mais recentes pesam mais
                        $weightedSum += $daysPerUnit * $weight;
                        $weightTotal += $weight;
                    }
                }

                if ($weightTotal > 0) {
                    $calculatedDaysPerUnit = $weightedSum / $weightTotal;
                }
            }
        }

        // Estratégia 3: Compra seguida de "finished" (acabou)
        if ($calculatedDaysPerUnit === null) {
            $lastPurchase = $movements->where('type', 'purchase')->last();
            $lastFinished = $movements->where('type', 'finished')->last();
            if ($lastPurchase && $lastFinished && $lastFinished->occurred_at->greaterThan($lastPurchase->occurred_at)) {
                $daysBetween = $lastPurchase->occurred_at->diffInSeconds($lastFinished->occurred_at) / 86400;
                $qtyPurchased = abs((float) $lastPurchase->quantity_delta);
                if ($daysBetween >= 0.5 && $qtyPurchased > 0) {
                    $calculatedDaysPerUnit = $daysBetween / $qtyPurchased;
                }
            }
        }

        if ($calculatedDaysPerUnit !== null) {
            $calculatedDaysPerUnit = round(max(0.1, min(365, $calculatedDaysPerUnit)), 2);
            $item->avg_duration_days = $calculatedDaysPerUnit;
        }

        $effectiveDuration = $item->getEffectiveDurationDays();

        if ($item->current_quantity <= 0) {
            $item->estimated_empty_at = now();
        } elseif ($effectiveDuration !== null) {
            $minutes = (int) round($item->current_quantity * $effectiveDuration * 1440);
            $item->estimated_empty_at = now()->addMinutes(max(1, $minutes));
        } else {
            $item->estimated_empty_at = null;
        }

        $item->save();

        return $item;
    }

    /**
     * Cria alerta imediato no sino quando item acaba ou entra na zona de estoque baixo.
     */
    public function maybeCreateImmediateAlert(PantryItem $item): ?PantryAlert
    {
        $status = $item->stock_status;
        if (! in_array($status, ['out', 'low'], true)) {
            return null;
        }

        // Evita duplicar alerta dentro de 24h
        if ($item->last_alerted_at && $item->last_alerted_at->greaterThan(now()->subHours(24))) {
            return null;
        }

        $item->loadMissing('product');
        $productName = $item->product?->name ?? 'Produto';
        $type = $status === 'out' ? 'out_of_stock' : 'running_low';

        $daysLeft = $item->estimated_days_remaining;
        if ($type === 'out_of_stock') {
            $title = "{$productName} acabou!";
            $message = "Seu estoque de {$productName} chegou a zero. Que tal adicionar à Lista de Compras?";
        } elseif ($daysLeft !== null) {
            $title = "{$productName} acabando em ~{$daysLeft}d";
            $message = "Restam {$item->current_quantity} {$item->stock_unit} de {$productName} (previsão de acabar em ~{$daysLeft} dias).";
        } else {
            $title = "Estoque baixo: {$productName}";
            $message = "Restam apenas {$item->current_quantity} {$item->stock_unit} de {$productName} em casa.";
        }

        $alert = PantryAlert::create([
            'household_id' => $item->household_id,
            'pantry_item_id' => $item->id,
            'type' => $type,
            'title' => $title,
            'message' => $message,
        ]);

        $item->update(['last_alerted_at' => now()]);

        return $alert;
    }

    /**
     * Varredura agendada diária: gera alertas e envia Web Push para todos os moradores da casa.
     */
    public function checkAndNotifyLowStock(): int
    {
        $notifiedCount = 0;

        $items = PantryItem::query()
            ->with(['product', 'household.members'])
            ->where(function ($q) {
                $q->whereNull('last_alerted_at')
                    ->orWhere('last_alerted_at', '<', now()->subDays(3));
            })
            ->get();

        foreach ($items as $item) {
            if (! in_array($item->stock_status, ['out', 'low'], true)) {
                continue;
            }

            $alert = $this->maybeCreateImmediateAlert($item);
            if (! $alert) {
                continue;
            }

            $notifiedCount++;

            foreach ($item->household?->members ?? [] as $member) {
                try {
                    if ($member->pushSubscriptions()->exists()) {
                        $member->notify(new GenericWebPushNotification(
                            title: '🦫 CapyStock: '.$alert->title,
                            body: $alert->message,
                            url: '/house',
                            data: [
                                'type' => 'capystock_low_stock',
                                'pantry_item_id' => $item->id,
                                'alert_id' => $alert->id,
                            ]
                        ));
                    }
                } catch (\Throwable $e) {
                    Log::warning('Falha ao enviar push do CapyStock', [
                        'user_id' => $member->id,
                        'item_id' => $item->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $notifiedCount;
    }
}
