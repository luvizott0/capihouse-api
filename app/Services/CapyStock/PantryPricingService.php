<?php

namespace App\Services\CapyStock;

use App\Models\PantryCity;
use App\Models\PantryHousehold;
use App\Models\PantryItem;
use App\Models\PantryProduct;
use App\Models\PantryPurchase;
use App\Models\PantryPurchaseItem;
use App\Models\PantryShoppingItem;
use App\Models\PantryStore;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class PantryPricingService
{
    /**
     * Lista todas as cidades disponíveis (pré-cadastradas + cidades com estabelecimentos da comunidade).
     */
    public function getAvailableCities(): array
    {
        $storeCounts = PantryStore::query()
            ->whereNotNull('city')
            ->where('city', '!=', '')
            ->get(['city', 'state'])
            ->groupBy(fn ($s) => PantryCity::normalizeName($s->city).'|'.strtoupper((string) $s->state))
            ->map->count();

        $cities = PantryCity::query()
            ->orderBy('name')
            ->get()
            ->map(function (PantryCity $city) use ($storeCounts) {
                $key = $city->normalized_name.'|'.strtoupper($city->state);

                return [
                    'id' => $city->id,
                    'city' => $city->name,
                    'state' => $city->state,
                    'label' => "{$city->name} - {$city->state}",
                    'stores_count' => (int) ($storeCounts[$key] ?? 0),
                ];
            })
            ->keyBy(fn ($c) => PantryCity::normalizeName($c['city']).'|'.strtoupper((string) $c['state']));

        // Inclui eventuais cidades legadas presentes apenas em pantry_stores
        PantryStore::query()
            ->whereNotNull('city')
            ->where('city', '!=', '')
            ->selectRaw('city, state, COUNT(*) as stores_count')
            ->groupBy('city', 'state')
            ->get()
            ->each(function ($row) use ($cities) {
                $state = strtoupper((string) $row->state);
                $key = PantryCity::normalizeName($row->city).'|'.$state;
                if (! $cities->has($key)) {
                    $cities->put($key, [
                        'id' => null,
                        'city' => $row->city,
                        'state' => $state ?: null,
                        'label' => $state ? "{$row->city} - {$state}" : $row->city,
                        'stores_count' => (int) $row->stores_count,
                    ]);
                }
            });

        return $cities
            ->sortBy('city')
            ->values()
            ->all();
    }

    /**
     * Estatísticas e histórico de preços de um produto, priorizando a cidade da casa do usuário.
     */
    public function getProductPriceStats(
        PantryProduct $product,
        PantryHousehold $household,
        string $regionMode = 'local',
        ?string $filterCity = null,
        int $days = 180
    ): array {
        $since = now()->subDays($days);

        $allRecords = PantryPurchaseItem::query()
            ->where('product_id', $product->id)
            ->whereHas('purchase', function ($q) use ($household, $since) {
                $q->where('purchased_at', '>=', $since)
                    ->where(function ($sub) use ($household) {
                        $sub->where('share_prices_with_community', true)
                            ->orWhere('household_id', $household->id);
                    });
            })
            ->with([
                'purchase:id,household_id,user_id,store_id,purchased_at',
                'purchase.store:id,name,type,neighborhood,city,state',
                'purchase.user:id,name,username,avatar_url',
            ])
            ->get()
            ->sortByDesc(fn ($item) => $item->purchase?->purchased_at?->timestamp ?? 0)
            ->values();

        $homeCityNorm = $this->normalizeCity($household->city);
        $filterCityNorm = $this->normalizeCity($filterCity);

        $isLocalRecord = function (PantryPurchaseItem $pi) use ($homeCityNorm): bool {
            if (! $homeCityNorm) {
                return false;
            }

            return $this->normalizeCity($pi->purchase?->store?->city) === $homeCityNorm;
        };

        $localRecords = $allRecords->filter($isLocalRecord)->values();
        $otherCityRecords = $allRecords->reject($isLocalRecord)->values();

        $isLocalFallback = false;
        if ($regionMode === 'city' && $filterCityNorm) {
            $activeRecords = $allRecords->filter(
                fn ($pi) => $this->normalizeCity($pi->purchase?->store?->city) === $filterCityNorm
            )->values();
        } elseif ($regionMode === 'local' && $homeCityNorm) {
            if ($localRecords->isNotEmpty()) {
                $activeRecords = $localRecords;
            } else {
                $activeRecords = $allRecords;
                $isLocalFallback = $allRecords->isNotEmpty();
            }
        } else {
            $activeRecords = $allRecords;
        }

        $extractMetricPrice = function (PantryPurchaseItem $pi): float {
            if ($pi->pricing_mode === 'weight' && $pi->price_per_kg !== null) {
                return (float) $pi->price_per_kg;
            }

            return (float) ($pi->unit_price ?: $pi->normalized_price ?: $pi->total_price);
        };

        $priceUnit = $product->pricing_mode === 'weight' ? 'kg' : ($product->default_stock_unit ?: 'un');

        $prices = $activeRecords->map($extractMetricPrice)->filter(fn ($p) => $p > 0)->values();
        $avgPrice = $prices->isNotEmpty() ? round($prices->avg(), 2) : null;
        $minPrice = $prices->isNotEmpty() ? round($prices->min(), 2) : null;
        $maxPrice = $prices->isNotEmpty() ? round($prices->max(), 2) : null;
        $lastPrice = $prices->isNotEmpty() ? round($prices->first(), 2) : null;

        // Tendência (últimos 30 dias vs anteriores)
        $recent30 = $activeRecords
            ->filter(fn ($pi) => $pi->purchase?->purchased_at?->greaterThanOrEqualTo(now()->subDays(30)))
            ->map($extractMetricPrice)->filter(fn ($p) => $p > 0);
        $older = $activeRecords
            ->filter(fn ($pi) => $pi->purchase?->purchased_at?->lessThan(now()->subDays(30)))
            ->map($extractMetricPrice)->filter(fn ($p) => $p > 0);

        $trendPercent = null;
        if ($recent30->isNotEmpty() && $older->isNotEmpty() && $older->avg() > 0) {
            $trendPercent = round((($recent30->avg() - $older->avg()) / $older->avg()) * 100, 1);
        }

        // Comparativo por estabelecimento
        $stores = $activeRecords
            ->filter(fn ($pi) => $pi->purchase?->store !== null)
            ->groupBy(fn ($pi) => $pi->purchase->store->id)
            ->map(function (Collection $group) use ($extractMetricPrice, $isLocalRecord, $priceUnit) {
                $first = $group->first();
                $store = $first->purchase->store;
                $groupPrices = $group->map($extractMetricPrice)->filter(fn ($p) => $p > 0);

                return [
                    'store_id' => $store->id,
                    'store_name' => $store->name,
                    'store_type' => $store->type,
                    'neighborhood' => $store->neighborhood,
                    'city' => $store->city,
                    'state' => $store->state,
                    'is_local' => $isLocalRecord($first),
                    'price_unit' => $priceUnit,
                    'avg_price' => $groupPrices->isNotEmpty() ? round($groupPrices->avg(), 2) : 0,
                    'min_price' => $groupPrices->isNotEmpty() ? round($groupPrices->min(), 2) : 0,
                    'last_price' => $groupPrices->isNotEmpty() ? round($groupPrices->first(), 2) : 0,
                    'last_seen_at' => $first->purchase->purchased_at?->toISOString(),
                    'reports_count' => $group->count(),
                ];
            })
            ->sortBy([
                fn ($a, $b) => ($b['is_local'] ? 1 : 0) <=> ($a['is_local'] ? 1 : 0),
                fn ($a, $b) => $a['avg_price'] <=> $b['avg_price'],
            ])
            ->values()
            ->all();

        // Histórico temporal (ordem crescente para gráfico)
        $history = $activeRecords
            ->reverse()
            ->values()
            ->map(fn (PantryPurchaseItem $pi) => [
                'id' => $pi->id,
                'date' => $pi->purchase?->purchased_at?->toISOString(),
                'brand' => $pi->brand,
                'price' => $extractMetricPrice($pi),
                'price_unit' => $priceUnit,
                'pricing_mode' => $pi->pricing_mode,
                'price_per_kg' => $pi->price_per_kg,
                'purchased_weight_grams' => $pi->purchased_weight_grams,
                'quantity' => $pi->quantity,
                'unit_price' => $pi->unit_price,
                'total_price' => $pi->total_price,
                'stock_quantity_added' => $pi->stock_quantity_added,
                'stock_unit' => $pi->stock_unit,
                'portion_size_grams' => $pi->portion_size_grams,
                'store_name' => $pi->purchase?->store?->name ?? 'Estabelecimento não informado',
                'city' => $pi->purchase?->store?->city,
                'state' => $pi->purchase?->store?->state,
                'is_local' => $isLocalRecord($pi),
                'reported_by' => $pi->purchase?->user?->name,
                'is_own_household' => $pi->purchase?->household_id === $household->id,
            ])
            ->all();

        return [
            'product' => $product->load('category'),
            'region_mode' => $regionMode,
            'home_city' => $household->city,
            'home_state' => $household->state,
            'is_local_fallback' => $isLocalFallback,
            'local_reports_count' => $localRecords->count(),
            'other_cities_reports_count' => $otherCityRecords->count(),
            'price_unit' => $priceUnit,
            'avg_price' => $avgPrice,
            'min_price' => $minPrice,
            'max_price' => $maxPrice,
            'last_price' => $lastPrice,
            'trend_percent' => $trendPercent,
            'sample_count' => $activeRecords->count(),
            'stores' => $stores,
            'history' => $history,
        ];
    }

    /**
     * Calcula "Onde comprar mais barato" para os itens da lista ou acabando em breve, priorizando a cidade do usuário.
     */
    public function getCheapestStoresForHousehold(
        PantryHousehold $household,
        string $regionMode = 'local',
        ?string $filterCity = null
    ): array {
        // Produtos de interesse: Lista de compras pendente + itens acabando/em falta
        $shoppingProductIds = PantryShoppingItem::query()
            ->where('household_id', $household->id)
            ->where('is_checked', false)
            ->whereNotNull('product_id')
            ->pluck('product_id');

        $lowStockProductIds = PantryItem::query()
            ->where('household_id', $household->id)
            ->get()
            ->filter(fn (PantryItem $item) => in_array($item->stock_status, ['out', 'low'], true))
            ->pluck('product_id');

        $targetProductIds = $shoppingProductIds->merge($lowStockProductIds)->unique()->values();

        // Se ainda não há itens na lista ou acabando, usa os últimos produtos do estoque da casa
        if ($targetProductIds->isEmpty()) {
            $targetProductIds = PantryItem::query()
                ->where('household_id', $household->id)
                ->latest('updated_at')
                ->limit(10)
                ->pluck('product_id');
        }

        $since = now()->subDays(90);

        $recordsQuery = PantryPurchaseItem::query()
            ->whereHas('purchase', function ($q) use ($household, $since) {
                $q->where('purchased_at', '>=', $since)
                    ->whereNotNull('store_id')
                    ->where(function ($sub) use ($household) {
                        $sub->where('share_prices_with_community', true)
                            ->orWhere('household_id', $household->id);
                    });
            })
            ->with([
                'product:id,name,brand,pricing_mode,default_stock_unit,category_id',
                'product.category:id,name,icon',
                'purchase:id,store_id,purchased_at,household_id',
                'purchase.store:id,name,type,neighborhood,city,state',
            ]);

        if ($targetProductIds->isNotEmpty()) {
            $recordsQuery->whereIn('product_id', $targetProductIds);
        }

        $records = $recordsQuery->get();

        $homeCityNorm = $this->normalizeCity($household->city);
        $filterCityNorm = $this->normalizeCity($filterCity);

        $isLocal = fn (PantryPurchaseItem $pi) => $homeCityNorm && $this->normalizeCity($pi->purchase?->store?->city) === $homeCityNorm;

        $isLocalFallback = false;
        if ($regionMode === 'city' && $filterCityNorm) {
            $filtered = $records->filter(fn ($pi) => $this->normalizeCity($pi->purchase?->store?->city) === $filterCityNorm);
        } elseif ($regionMode === 'local' && $homeCityNorm) {
            $localOnly = $records->filter($isLocal);
            if ($localOnly->isNotEmpty()) {
                $filtered = $localOnly;
            } else {
                $filtered = $records;
                $isLocalFallback = $records->isNotEmpty();
            }
        } else {
            $filtered = $records;
        }

        $metric = fn (PantryPurchaseItem $pi) => $pi->pricing_mode === 'weight' && $pi->price_per_kg
            ? (float) $pi->price_per_kg
            : (float) ($pi->unit_price ?: $pi->total_price);

        // Para cada produto, encontra o estabelecimento mais barato e a média geral
        $bestByProduct = [];
        foreach ($filtered->groupBy('product_id') as $productId => $productRecords) {
            $overallAvg = $productRecords->map($metric)->filter(fn ($p) => $p > 0)->avg();
            if (! $overallAvg) {
                continue;
            }

            $byStore = $productRecords->groupBy(fn ($pi) => $pi->purchase->store_id)->map(function (Collection $g) use ($metric, $isLocal) {
                $latest = $g->sortByDesc(fn ($pi) => $pi->purchase->purchased_at?->timestamp ?? 0)->first();
                $avg = $g->map($metric)->filter(fn ($p) => $p > 0)->avg();

                return [
                    'store' => $latest->purchase->store,
                    'product' => $latest->product,
                    'avg_price' => round((float) $avg, 2),
                    'last_price' => round($metric($latest), 2),
                    'price_unit' => $latest->pricing_mode === 'weight' ? 'kg' : ($latest->product?->default_stock_unit ?: 'un'),
                    'last_seen_at' => $latest->purchase->purchased_at?->toISOString(),
                    'is_local' => $isLocal($latest),
                    'reports_count' => $g->count(),
                ];
            })->sortBy('avg_price')->values();

            $cheapest = $byStore->first();
            if ($cheapest) {
                $savingsPercent = $overallAvg > 0
                    ? round((($overallAvg - $cheapest['avg_price']) / $overallAvg) * 100, 1)
                    : 0;

                $bestByProduct[] = [
                    'product_id' => $cheapest['product']->id,
                    'product_name' => $cheapest['product']->name,
                    'category_icon' => $cheapest['product']->category?->icon ?? 'package',
                    'store_id' => $cheapest['store']->id,
                    'store_name' => $cheapest['store']->name,
                    'store_type' => $cheapest['store']->type,
                    'neighborhood' => $cheapest['store']->neighborhood,
                    'city' => $cheapest['store']->city,
                    'state' => $cheapest['store']->state,
                    'is_local' => $cheapest['is_local'],
                    'best_price' => $cheapest['avg_price'],
                    'community_avg_price' => round((float) $overallAvg, 2),
                    'savings_percent' => max(0, $savingsPercent),
                    'price_unit' => $cheapest['price_unit'],
                    'last_seen_at' => $cheapest['last_seen_at'],
                    'reports_count' => $cheapest['reports_count'],
                ];
            }
        }

        // Agrupa também por estabelecimento para mostrar "Melhores estabelecimentos"
        $storeRanking = collect($bestByProduct)
            ->groupBy('store_id')
            ->map(function (Collection $deals) {
                $first = $deals->first();

                return [
                    'store_id' => $first['store_id'],
                    'store_name' => $first['store_name'],
                    'store_type' => $first['store_type'],
                    'neighborhood' => $first['neighborhood'],
                    'city' => $first['city'],
                    'state' => $first['state'],
                    'is_local' => $first['is_local'],
                    'winning_items_count' => $deals->count(),
                    'avg_savings_percent' => round($deals->avg('savings_percent'), 1),
                    'items' => $deals->take(4)->values()->all(),
                ];
            })
            ->sortBy([
                fn ($a, $b) => ($b['is_local'] ? 1 : 0) <=> ($a['is_local'] ? 1 : 0),
                fn ($a, $b) => $b['winning_items_count'] <=> $a['winning_items_count'],
            ])
            ->values()
            ->all();

        return [
            'region_mode' => $regionMode,
            'home_city' => $household->city,
            'home_state' => $household->state,
            'is_local_fallback' => $isLocalFallback,
            'deals' => collect($bestByProduct)->sortByDesc('savings_percent')->take(8)->values()->all(),
            'stores' => $storeRanking,
        ];
    }

    /**
     * Estatísticas de gastos mensais (Previsto no mês, Gasto até agora, % vs mês passado, categorias e lojas).
     */
    public function getSpendingStats(PantryHousehold $household, int $months = 6): array
    {
        $now = now();
        $startOfCurrentMonth = $now->copy()->startOfMonth();
        $startOfPrevMonth = $now->copy()->subMonthNoOverflow()->startOfMonth();
        $endOfPrevMonth = $now->copy()->subMonthNoOverflow()->endOfMonth();

        $currentMonthSpend = (float) PantryPurchase::query()
            ->where('household_id', $household->id)
            ->where('purchased_at', '>=', $startOfCurrentMonth)
            ->sum('total_amount');

        $previousMonthSpend = (float) PantryPurchase::query()
            ->where('household_id', $household->id)
            ->whereBetween('purchased_at', [$startOfPrevMonth, $endOfPrevMonth])
            ->sum('total_amount');

        // Série dos últimos N meses
        $monthlySeries = [];
        $historicalTotals = [];

        for ($i = $months - 1; $i >= 0; $i--) {
            $monthStart = $now->copy()->subMonthsNoOverflow($i)->startOfMonth();
            $monthEnd = $now->copy()->subMonthsNoOverflow($i)->endOfMonth();
            $total = round((float) PantryPurchase::query()
                ->where('household_id', $household->id)
                ->whereBetween('purchased_at', [$monthStart, $monthEnd])
                ->sum('total_amount'), 2);

            $monthlySeries[] = [
                'month' => $monthStart->format('Y-m'),
                'label' => ucfirst($monthStart->locale('pt_BR')->translatedFormat('M')),
                'total' => $total,
            ];

            if ($i > 0 && $total > 0) {
                $historicalTotals[] = $total;
            }
        }

        $predictedMonthSpend = count($historicalTotals) > 0
            ? round(array_sum($historicalTotals) / count($historicalTotals), 2)
            : round($currentMonthSpend, 2);

        $vsLastMonthPercent = null;
        if ($previousMonthSpend > 0) {
            $vsLastMonthPercent = round((($currentMonthSpend - $previousMonthSpend) / $previousMonthSpend) * 100, 1);
        }

        // Gastos por categoria (últimos 90 dias)
        $since90 = $now->copy()->subDays(90);
        $purchaseItems = PantryPurchaseItem::query()
            ->whereHas('purchase', fn ($q) => $q->where('household_id', $household->id)->where('purchased_at', '>=', $since90))
            ->with(['product.category:id,name,icon', 'purchase.store:id,name,city,state'])
            ->get();

        $byCategory = $purchaseItems
            ->groupBy(fn ($pi) => $pi->product?->category?->name ?? 'Outros')
            ->map(function (Collection $group, string $name) {
                return [
                    'name' => $name,
                    'icon' => $group->first()->product?->category?->icon ?? 'package',
                    'total' => round($group->sum('total_price'), 2),
                    'items_count' => $group->count(),
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->all();

        $byStore = PantryPurchase::query()
            ->where('household_id', $household->id)
            ->where('purchased_at', '>=', $since90)
            ->with('store:id,name,type,city,state')
            ->get()
            ->groupBy(fn ($p) => $p->store?->name ?? 'Sem estabelecimento')
            ->map(function (Collection $group, string $name) {
                $store = $group->first()->store;

                return [
                    'store_id' => $store?->id,
                    'name' => $name,
                    'city' => $store?->city,
                    'state' => $store?->state,
                    'total' => round($group->sum('total_amount'), 2),
                    'visits' => $group->count(),
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->all();

        return [
            'predicted_month_spend' => $predictedMonthSpend,
            'current_month_spend' => round($currentMonthSpend, 2),
            'previous_month_spend' => round($previousMonthSpend, 2),
            'vs_last_month_percent' => $vsLastMonthPercent,
            'monthly_series' => $monthlySeries,
            'by_category' => $byCategory,
            'by_store' => $byStore,
        ];
    }

    private function normalizeCity(?string $city): ?string
    {
        if (! $city || trim($city) === '') {
            return null;
        }

        return Str::of($city)->ascii()->lower()->trim()->replaceMatches('/\s+/', ' ')->toString();
    }
}
