<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PantryAlert;
use App\Models\PantryCategory;
use App\Models\PantryHousehold;
use App\Models\PantryHouseholdInvite;
use App\Models\PantryItem;
use App\Models\PantryProduct;
use App\Models\PantryPurchase;
use App\Models\PantryShoppingItem;
use App\Models\PantryStockMovement;
use App\Models\PantryStore;
use App\Models\User;
use App\Services\CapyStock\PantryConsumptionService;
use App\Services\CapyStock\PantryHouseholdService;
use App\Services\CapyStock\PantryPricingService;
use App\Services\CapyStock\PantryReceiptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CapyStockController extends Controller
{
    public function __construct(
        private readonly PantryHouseholdService $householdService,
        private readonly PantryConsumptionService $consumptionService,
        private readonly PantryPricingService $pricingService,
        private readonly PantryReceiptService $receiptService,
    ) {}

    private function resolveHousehold(Request $request): PantryHousehold
    {
        $preferredId = $request->header('X-Household-Id') ?? $request->input('household_id');

        return $this->householdService->getActiveHousehold(
            $request->user(),
            $preferredId ? (int) $preferredId : null
        );
    }

    // =========================================================================
    // 1. DASHBOARD & ALERTAS
    // =========================================================================

    public function dashboard(Request $request): JsonResponse
    {
        $user = $request->user();
        $household = $this->resolveHousehold($request);

        $regionMode = $request->input('region_mode', 'local');
        $filterCity = $request->input('city');

        // Todos os itens do estoque da casa
        $items = PantryItem::query()
            ->where('household_id', $household->id)
            ->with(['product.category'])
            ->get();

        // Quais produtos já estão na lista de compras pendente
        $shoppingProductIds = PantryShoppingItem::query()
            ->where('household_id', $household->id)
            ->where('is_checked', false)
            ->whereNotNull('product_id')
            ->pluck('product_id')
            ->flip();

        $shoppingPendingCount = PantryShoppingItem::query()
            ->where('household_id', $household->id)
            ->where('is_checked', false)
            ->count();

        // Itens acabando em breve ou em falta, ordenados por urgência
        $lowStockItems = $items
            ->filter(fn (PantryItem $item) => in_array($item->stock_status, ['out', 'low'], true))
            ->sortBy(function (PantryItem $item) {
                if ($item->current_quantity <= 0) {
                    return -1;
                }

                return $item->estimated_days_remaining ?? 999;
            })
            ->values()
            ->map(function (PantryItem $item) use ($shoppingProductIds) {
                $arr = $item->toArray();
                $arr['in_shopping_list'] = isset($shoppingProductIds[$item->product_id]);

                return $arr;
            });

        $unreadAlertsCount = PantryAlert::query()
            ->where('household_id', $household->id)
            ->whereNull('read_at')
            ->count();

        $pendingInvitesCount = PantryHouseholdInvite::query()
            ->where('invited_user_id', $user->id)
            ->where('status', 'pending')
            ->count();

        $spending = $this->pricingService->getSpendingStats($household, 6);
        $cheapestStores = $this->pricingService->getCheapestStoresForHousehold($household, $regionMode, $filterCity);

        return response()->json([
            'household' => $household,
            'unread_alerts_count' => $unreadAlertsCount,
            'pending_invites_count' => $pendingInvitesCount,
            'shopping_pending_count' => $shoppingPendingCount,
            'total_items_count' => $items->count(),
            'low_stock_count' => $lowStockItems->count(),
            'low_stock_items' => $lowStockItems->take(10)->values(),
            'spending' => [
                'predicted_month_spend' => $spending['predicted_month_spend'],
                'current_month_spend' => $spending['current_month_spend'],
                'previous_month_spend' => $spending['previous_month_spend'],
                'vs_last_month_percent' => $spending['vs_last_month_percent'],
            ],
            'cheapest_stores' => $cheapestStores,
            'available_cities' => $this->pricingService->getAvailableCities(),
        ]);
    }

    public function alerts(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $alerts = PantryAlert::query()
            ->where('household_id', $household->id)
            ->with(['item.product.category'])
            ->latest()
            ->limit(50)
            ->get();

        return response()->json([
            'alerts' => $alerts,
            'unread_count' => $alerts->whereNull('read_at')->count(),
        ]);
    }

    public function markAlertRead(Request $request, int $id): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $alert = PantryAlert::query()
            ->where('household_id', $household->id)
            ->findOrFail($id);

        $alert->update(['read_at' => now()]);

        return response()->json(['alert' => $alert]);
    }

    public function markAllAlertsRead(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        PantryAlert::query()
            ->where('household_id', $household->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['message' => 'Alertas marcados como lidos.']);
    }

    // =========================================================================
    // 2. CASA COMPARTILHADA & CONVITES
    // =========================================================================

    public function householdShow(Request $request): JsonResponse
    {
        $user = $request->user();
        $household = $this->resolveHousehold($request);
        $households = $this->householdService->getUserHouseholds($user);

        $sentInvites = PantryHouseholdInvite::query()
            ->where('household_id', $household->id)
            ->where('status', 'pending')
            ->with('invitedUser:id,name,username,avatar_url')
            ->latest()
            ->get();

        $receivedInvites = PantryHouseholdInvite::query()
            ->where('invited_user_id', $user->id)
            ->where('status', 'pending')
            ->with(['household:id,name,city,state', 'invitedBy:id,name,username,avatar_url'])
            ->latest()
            ->get();

        return response()->json([
            'household' => $household,
            'households' => $households,
            'locations' => $this->householdService->getHouseholdLocations($household),
            'sent_invites' => $sentInvites,
            'received_invites' => $receivedInvites,
            'available_cities' => $this->pricingService->getAvailableCities(),
        ]);
    }

    public function householdUpdate(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:120',
            'city' => 'nullable|string|max:120',
            'state' => 'nullable|string|size:2',
        ]);

        if (isset($validated['state'])) {
            $validated['state'] = strtoupper(trim($validated['state']));
        }
        if (isset($validated['city'])) {
            $validated['city'] = trim($validated['city']) ?: null;
        }

        $household->update($validated);

        if (! empty($validated['city']) && ! empty($validated['state'])) {
            $this->householdService->ensureCity($validated['city'], $validated['state'], $request->user()->id);
        }

        return response()->json([
            'household' => $household->fresh('members:id,name,username,avatar_url'),
        ]);
    }

    public function searchCommunityUsers(Request $request): JsonResponse
    {
        $q = trim((string) $request->input('q', ''));
        $user = $request->user();

        $users = User::query()
            ->where('id', '!=', $user->id)
            ->where('status', 'approved')
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($sub) use ($q) {
                    $sub->where('name', 'like', "%{$q}%")
                        ->orWhere('username', 'like', "%{$q}%");
                });
            })
            ->select(['id', 'name', 'username', 'avatar_url'])
            ->orderBy('name')
            ->limit(20)
            ->get();

        return response()->json(['users' => $users]);
    }

    public function inviteMember(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);
        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
        ]);

        $targetUser = User::findOrFail($validated['user_id']);
        $invite = $this->householdService->inviteUser($household, $request->user(), $targetUser);

        return response()->json(['invite' => $invite], 201);
    }

    public function respondInvite(Request $request, int $inviteId): JsonResponse
    {
        $validated = $request->validate([
            'action' => 'required|in:accept,decline',
        ]);

        $invite = PantryHouseholdInvite::findOrFail($inviteId);
        $updated = $this->householdService->respondInvite(
            $invite,
            $request->user(),
            $validated['action'] === 'accept'
        );

        return response()->json(['invite' => $updated]);
    }

    public function removeMember(Request $request, int $userId): JsonResponse
    {
        $household = $this->resolveHousehold($request);
        $this->householdService->removeMember($household, $request->user(), $userId);

        return response()->json(['message' => 'Morador removido da casa com sucesso.']);
    }

    public function locations(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        return response()->json([
            'locations' => $this->householdService->getHouseholdLocations($household),
        ]);
    }

    public function storeLocation(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $validated = $request->validate([
            'name' => 'required|string|max:60',
        ]);

        $location = $this->householdService->ensureLocation(
            $household,
            $validated['name'],
            $request->user()->id
        );

        return response()->json([
            'location' => $location,
            'locations' => $this->householdService->getHouseholdLocations($household),
        ], 201);
    }

    public function destroyLocation(Request $request, int $id): JsonResponse
    {
        $household = $this->resolveHousehold($request);
        $this->householdService->deleteLocation($household, $id);

        return response()->json([
            'message' => 'Local removido com sucesso.',
            'locations' => $this->householdService->getHouseholdLocations($household),
        ]);
    }

    // =========================================================================
    // 3. CATEGORIAS, PRODUTOS & ESTABELECIMENTOS COLABORATIVOS
    // =========================================================================

    public function categories(): JsonResponse
    {
        $this->householdService->ensureCategoriesSeeded();

        return response()->json([
            'categories' => PantryCategory::query()->orderBy('sort_order')->get(),
        ]);
    }

    public function cities(): JsonResponse
    {
        $this->householdService->ensureCitiesSeeded();

        return response()->json([
            'cities' => $this->pricingService->getAvailableCities(),
        ]);
    }

    public function storeCity(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:120',
            'state' => 'required|string|size:2',
        ]);

        $city = $this->householdService->ensureCity($validated['name'], $validated['state'], $request->user()->id);

        return response()->json([
            'city' => [
                'id' => $city->id,
                'city' => $city->name,
                'state' => $city->state,
                'label' => "{$city->name} - {$city->state}",
                'stores_count' => 0,
            ],
        ], 201);
    }

    public function products(Request $request): JsonResponse
    {
        $q = trim((string) $request->input('q', ''));
        $categoryId = $request->input('category_id');
        $barcode = trim((string) $request->input('barcode', ''));

        $query = PantryProduct::query()->with('category');

        if ($barcode !== '') {
            $query->where('barcode', $barcode);
        } elseif ($q !== '') {
            $norm = Str::of($q)->ascii()->lower()->toString();
            $query->where(function ($sub) use ($q, $norm) {
                $sub->where('normalized_name', 'like', "%{$norm}%")
                    ->orWhere('name', 'like', "%{$q}%")
                    ->orWhere('brand', 'like', "%{$q}%");
            });
        }

        if ($categoryId) {
            $query->where('category_id', $categoryId);
        }

        $products = $query->orderBy('name')->limit(40)->get();

        return response()->json(['products' => $products]);
    }

    public function storeProduct(Request $request): JsonResponse
    {
        $this->householdService->ensureCategoriesSeeded();

        $validated = $request->validate([
            'name' => 'required|string|max:160',
            'brand' => 'nullable|string|max:100',
            'category_id' => 'nullable|integer|exists:pantry_categories,id',
            'barcode' => 'nullable|string|max:64',
            'pricing_mode' => 'nullable|in:unit,weight',
            'default_stock_unit' => 'nullable|string|max:24',
            'default_portion_grams' => 'nullable|integer|min:1|max:50000',
            'package_size' => 'nullable|numeric|min:0.001|max:100000',
            'package_unit' => 'nullable|in:g,kg,ml,L,un',
        ]);

        // Deduplicação por produto base + tamanho normalizado (sem marca! Marca funciona como variante)
        $canonicalKey = PantryProduct::buildCanonicalKey(
            $validated['name'],
            isset($validated['package_size']) ? (float) $validated['package_size'] : null,
            $validated['package_unit'] ?? null
        );

        $existing = PantryProduct::query()
            ->where('normalized_name', $canonicalKey)
            ->when(! empty($validated['barcode']), fn ($q) => $q->orWhere('barcode', $validated['barcode']))
            ->first();

        if ($existing) {
            if (! empty($validated['brand'])) {
                $existing->addKnownBrand($validated['brand']);
            }

            return response()->json([
                'product' => $existing->fresh('category'),
                'existed' => true,
                'selected_brand' => ! empty($validated['brand']) ? trim($validated['brand']) : $existing->brand,
            ]);
        }

        $category = ! empty($validated['category_id'])
            ? PantryCategory::find($validated['category_id'])
            : PantryCategory::where('slug', 'outros')->first();

        $pricingMode = $validated['pricing_mode'] ?? $category?->default_pricing_mode ?? 'unit';

        $product = PantryProduct::create([
            'name' => trim($validated['name']),
            'brand' => isset($validated['brand']) ? (trim($validated['brand']) ?: null) : null,
            'category_id' => $category?->id,
            'barcode' => $validated['barcode'] ?? null,
            'pricing_mode' => $pricingMode,
            'default_stock_unit' => $validated['default_stock_unit'] ?? ($pricingMode === 'weight' && $category?->slug === 'carnes-aves' ? 'porção' : 'un'),
            'default_portion_grams' => $validated['default_portion_grams'] ?? ($category?->slug === 'carnes-aves' ? 300 : null),
            'package_size' => $validated['package_size'] ?? null,
            'package_unit' => $validated['package_unit'] ?? null,
            'created_by_user_id' => $request->user()->id,
        ]);

        return response()->json(['product' => $product->load('category'), 'existed' => false], 201);
    }

    public function updateProduct(Request $request, int $id): JsonResponse
    {
        $product = PantryProduct::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:160',
            'brand' => 'nullable|string|max:100',
            'category_id' => 'nullable|integer|exists:pantry_categories,id',
            'barcode' => 'nullable|string|max:64',
            'pricing_mode' => 'sometimes|in:unit,weight',
            'default_stock_unit' => 'sometimes|string|max:24',
            'default_portion_grams' => 'nullable|integer|min:1|max:50000',
            'package_size' => 'nullable|numeric|min:0.001|max:100000',
            'package_unit' => 'nullable|in:g,kg,ml,L,un',
        ]);

        $nextName = array_key_exists('name', $validated) ? trim($validated['name']) : $product->name;
        $nextSize = array_key_exists('package_size', $validated)
            ? ($validated['package_size'] !== null ? (float) $validated['package_size'] : null)
            : $product->package_size;
        $nextUnit = array_key_exists('package_unit', $validated)
            ? $validated['package_unit']
            : $product->package_unit;

        $canonicalKey = PantryProduct::buildCanonicalKey($nextName, $nextSize, $nextUnit);

        $conflict = PantryProduct::query()
            ->where('normalized_name', $canonicalKey)
            ->where('id', '!=', $product->id)
            ->first();

        if ($conflict) {
            return response()->json([
                'message' => "Já existe outro produto no catálogo com esse nome e tamanho ({$conflict->name}".($conflict->package_label ? " {$conflict->package_label}" : '').').',
            ], 422);
        }

        if (array_key_exists('name', $validated)) {
            $validated['name'] = $nextName;
        }
        if (array_key_exists('brand', $validated)) {
            $validated['brand'] = $validated['brand'] ? trim($validated['brand']) : null;
        }

        $product->update($validated);

        return response()->json(['product' => $product->fresh('category')]);
    }

    public function stores(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);
        $q = trim((string) $request->input('q', ''));
        $city = trim((string) $request->input('city', ''));
        $type = $request->input('type');

        $query = PantryStore::query();

        if ($q !== '') {
            $norm = Str::of($q)->ascii()->lower()->toString();
            $query->where(function ($sub) use ($q, $norm) {
                $sub->where('normalized_name', 'like', "%{$norm}%")
                    ->orWhere('name', 'like', "%{$q}%")
                    ->orWhere('neighborhood', 'like', "%{$q}%");
            });
        }

        if ($city !== '') {
            $query->where('city', 'like', "%{$city}%");
        }

        if ($type) {
            $query->where('type', $type);
        }

        $stores = $query->orderBy('name')->limit(60)->get();

        // Prioriza estabelecimentos da cidade da casa no topo da lista
        $homeCity = $household->city ? Str::of($household->city)->ascii()->lower()->toString() : null;
        if ($homeCity) {
            $stores = $stores->sortByDesc(
                fn (PantryStore $s) => $s->city && Str::of($s->city)->ascii()->lower()->toString() === $homeCity ? 1 : 0
            )->values();
        }

        return response()->json(['stores' => $stores]);
    }

    public function storeCreate(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $validated = $request->validate([
            'name' => 'required|string|max:140',
            'type' => 'nullable|in:mercado,atacarejo,farmacia,hortifruti,acougue,padaria,petshop,online,outro',
            'neighborhood' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:120',
            'state' => 'nullable|string|size:2',
        ]);

        $city = trim((string) ($validated['city'] ?? $household->city ?? '')) ?: null;
        $state = strtoupper(trim((string) ($validated['state'] ?? $household->state ?? ''))) ?: null;

        if ($city && $state) {
            $this->householdService->ensureCity($city, $state, $request->user()->id);
        }

        $normalized = PantryStore::normalizeName($validated['name'], $city);
        $existing = PantryStore::query()->where('normalized_name', $normalized)->first();

        if ($existing) {
            return response()->json(['store' => $existing, 'existed' => true]);
        }

        $store = PantryStore::create([
            'name' => trim($validated['name']),
            'type' => $validated['type'] ?? 'mercado',
            'neighborhood' => isset($validated['neighborhood']) ? (trim($validated['neighborhood']) ?: null) : null,
            'city' => $city,
            'state' => $state,
            'created_by_user_id' => $request->user()->id,
        ]);

        return response()->json(['store' => $store, 'existed' => false], 201);
    }

    public function updateStore(Request $request, int $id): JsonResponse
    {
        $store = PantryStore::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:140',
            'type' => 'sometimes|in:mercado,atacarejo,farmacia,hortifruti,acougue,padaria,petshop,online,outro',
            'neighborhood' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:120',
            'state' => 'nullable|string|size:2',
        ]);

        if (array_key_exists('name', $validated)) {
            $validated['name'] = trim($validated['name']);
        }
        if (array_key_exists('neighborhood', $validated)) {
            $validated['neighborhood'] = $validated['neighborhood'] ? trim($validated['neighborhood']) : null;
        }
        if (array_key_exists('city', $validated)) {
            $validated['city'] = $validated['city'] ? trim($validated['city']) : null;
        }
        if (array_key_exists('state', $validated)) {
            $validated['state'] = $validated['state'] ? strtoupper(trim($validated['state'])) : null;
        }

        $city = $validated['city'] ?? $store->city;
        $state = $validated['state'] ?? $store->state;
        if ($city && $state) {
            $this->householdService->ensureCity($city, $state, $request->user()->id);
        }

        $store->update($validated);

        return response()->json(['store' => $store->fresh()]);
    }

    public function destroyStore(int $id): JsonResponse
    {
        $store = PantryStore::findOrFail($id);
        $store->delete();

        return response()->json(['message' => 'Estabelecimento removido com sucesso.']);
    }

    // =========================================================================
    // 4. ESTOQUE DOMÉSTICO (MINHA CASA)
    // =========================================================================

    public function items(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $search = trim((string) $request->input('search', ''));
        $location = $request->input('location');
        $categoryId = $request->input('category_id');
        $pricingMode = $request->input('pricing_mode'); // unit | weight
        $inShoppingList = $request->input('in_shopping_list'); // yes | no
        $status = $request->input('status'); // all | low | out | ok

        $query = PantryItem::query()
            ->where('household_id', $household->id)
            ->with(['product.category']);

        if ($location && $location !== 'Todos') {
            $query->where('location', $location);
        }

        if ($categoryId) {
            $query->whereHas('product', fn ($q) => $q->where('category_id', $categoryId));
        }

        if ($pricingMode && in_array($pricingMode, ['unit', 'weight'], true)) {
            $query->whereHas('product', fn ($q) => $q->where('pricing_mode', $pricingMode));
        }

        if ($search !== '') {
            $norm = Str::of($search)->ascii()->lower()->toString();
            $query->whereHas('product', function ($q) use ($search, $norm) {
                $q->where('normalized_name', 'like', "%{$norm}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('brand', 'like', "%{$search}%")
                    ->orWhere('known_brands', 'like', "%{$search}%");
            });
        }

        $shoppingProductIds = PantryShoppingItem::query()
            ->where('household_id', $household->id)
            ->where('is_checked', false)
            ->whereNotNull('product_id')
            ->pluck('product_id')
            ->flip();

        $items = $query->get();

        if ($inShoppingList === 'yes') {
            $items = $items->filter(fn (PantryItem $i) => isset($shoppingProductIds[$i->product_id]));
        } elseif ($inShoppingList === 'no') {
            $items = $items->filter(fn (PantryItem $i) => ! isset($shoppingProductIds[$i->product_id]));
        }

        if ($status === 'low') {
            $items = $items->filter(fn (PantryItem $i) => in_array($i->stock_status, ['out', 'low'], true));
        } elseif ($status === 'out') {
            $items = $items->filter(fn (PantryItem $i) => $i->stock_status === 'out');
        } elseif ($status === 'ok') {
            $items = $items->filter(fn (PantryItem $i) => $i->stock_status === 'ok');
        }

        $sorted = $items
            ->sortBy([
                fn (PantryItem $a, PantryItem $b) => match ($a->stock_status) {
                    'out' => 0,
                    'low' => 1,
                    default => 2,
                } <=> match ($b->stock_status) {
                    'out' => 0,
                    'low' => 1,
                    default => 2,
                },
                fn (PantryItem $a, PantryItem $b) => ($a->product?->name ?? '') <=> ($b->product?->name ?? ''),
            ])
            ->values()
            ->map(function (PantryItem $item) use ($shoppingProductIds) {
                $arr = $item->toArray();
                $arr['in_shopping_list'] = isset($shoppingProductIds[$item->product_id]);

                return $arr;
            });

        $householdLocations = $this->householdService->getHouseholdLocations($household);

        return response()->json([
            'items' => $sorted,
            'locations' => $householdLocations->pluck('name')->values()->all(),
            'location_records' => $householdLocations,
        ]);
    }

    public function storeItem(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $validated = $request->validate([
            'product_id' => 'required|integer|exists:pantry_products,id',
            'location' => 'nullable|string|max:60',
            'stock_unit' => 'nullable|string|max:24',
            'portion_size_grams' => 'nullable|integer|min:1|max:50000',
            'current_quantity' => 'required|numeric|min:0|max:100000',
            'min_quantity' => 'nullable|numeric|min:0|max:100000',
            'alert_days_before' => 'nullable|integer|min:1|max:60',
            'manual_duration_days' => 'nullable|numeric|min:0.1|max:365',
            'notes' => 'nullable|string|max:500',
        ]);

        $product = PantryProduct::with('category')->findOrFail($validated['product_id']);
        $locationName = trim((string) ($validated['location'] ?? $product->category?->default_location ?? 'Despensa')) ?: 'Despensa';
        $this->householdService->ensureLocation($household, $locationName, $request->user()->id);

        $item = PantryItem::updateOrCreate(
            [
                'household_id' => $household->id,
                'product_id' => $product->id,
            ],
            [
                'location' => $locationName,
                'stock_unit' => $validated['stock_unit'] ?? $product->default_stock_unit ?? 'un',
                'portion_size_grams' => $validated['portion_size_grams'] ?? $product->default_portion_grams,
                'current_quantity' => round((float) $validated['current_quantity'], 3),
                'min_quantity' => round((float) ($validated['min_quantity'] ?? 1), 3),
                'alert_days_before' => $validated['alert_days_before'] ?? 3,
                'manual_duration_days' => $validated['manual_duration_days'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]
        );

        PantryStockMovement::create([
            'pantry_item_id' => $item->id,
            'user_id' => $request->user()->id,
            'type' => 'adjustment',
            'quantity_delta' => $item->current_quantity,
            'quantity_after' => $item->current_quantity,
            'notes' => 'Cadastro inicial / ajuste de estoque',
            'occurred_at' => now(),
        ]);

        $this->consumptionService->recalculateDurationAndEstimate($item);

        return response()->json(['item' => $item->fresh(['product.category'])], 201);
    }

    public function showItem(Request $request, int $id): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $item = PantryItem::query()
            ->where('household_id', $household->id)
            ->with(['product.category'])
            ->findOrFail($id);

        $movements = PantryStockMovement::query()
            ->where('pantry_item_id', $item->id)
            ->with('user:id,name,username,avatar_url')
            ->latest('occurred_at')
            ->limit(30)
            ->get();

        $priceStats = $this->pricingService->getProductPriceStats(
            $item->product,
            $household,
            $request->input('region_mode', 'local'),
            $request->input('city')
        );

        $inShoppingList = PantryShoppingItem::query()
            ->where('household_id', $household->id)
            ->where('product_id', $item->product_id)
            ->where('is_checked', false)
            ->exists();

        return response()->json([
            'item' => array_merge($item->toArray(), ['in_shopping_list' => $inShoppingList]),
            'movements' => $movements,
            'price_stats' => $priceStats,
        ]);
    }

    public function updateItem(Request $request, int $id): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $item = PantryItem::query()
            ->where('household_id', $household->id)
            ->findOrFail($id);

        $validated = $request->validate([
            'location' => 'sometimes|string|max:60',
            'stock_unit' => 'sometimes|string|max:24',
            'portion_size_grams' => 'nullable|integer|min:1|max:50000',
            'current_quantity' => 'sometimes|numeric|min:0|max:100000',
            'min_quantity' => 'sometimes|numeric|min:0|max:100000',
            'alert_days_before' => 'sometimes|integer|min:1|max:60',
            'manual_duration_days' => 'nullable|numeric|min:0.1|max:365',
            'notes' => 'nullable|string|max:500',
        ]);

        $oldQty = (float) $item->current_quantity;
        if (! empty($validated['location'])) {
            $validated['location'] = trim($validated['location']);
            $this->householdService->ensureLocation($household, $validated['location'], $request->user()->id);
        }
        $item->update($validated);

        if (isset($validated['current_quantity'])) {
            $newQty = (float) $validated['current_quantity'];
            $delta = round($newQty - $oldQty, 3);
            if ($delta != 0.0) {
                PantryStockMovement::create([
                    'pantry_item_id' => $item->id,
                    'user_id' => $request->user()->id,
                    'type' => $delta < 0 ? ($newQty <= 0 ? 'finished' : 'consume') : 'adjustment',
                    'quantity_delta' => $delta,
                    'quantity_after' => $newQty,
                    'notes' => 'Ajuste manual no estoque',
                    'occurred_at' => now(),
                ]);
            }
        }

        $this->consumptionService->recalculateDurationAndEstimate($item);

        return response()->json(['item' => $item->fresh(['product.category'])]);
    }

    public function destroyItem(Request $request, int $id): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $item = PantryItem::query()
            ->where('household_id', $household->id)
            ->findOrFail($id);

        $item->delete();

        return response()->json(['message' => 'Item removido do estoque.']);
    }

    public function consumeItem(Request $request, int $id): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $item = PantryItem::query()
            ->where('household_id', $household->id)
            ->findOrFail($id);

        $validated = $request->validate([
            'amount' => 'nullable|numeric|min:0.01|max:100000',
            'mark_finished' => 'nullable|boolean',
            'notes' => 'nullable|string|max:255',
        ]);

        $updated = $this->consumptionService->recordConsumption(
            $item,
            $request->user(),
            (float) ($validated['amount'] ?? 1),
            (bool) ($validated['mark_finished'] ?? false),
            $validated['notes'] ?? null
        );

        return response()->json(['item' => $updated]);
    }

    // =========================================================================
    // 5. COMPRAS (UNITÁRIAS & POR PESO/PORÇÕES)
    // =========================================================================

    public function purchases(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $purchases = PantryPurchase::query()
            ->where('household_id', $household->id)
            ->with(['store', 'user:id,name,username,avatar_url', 'items.product.category'])
            ->latest('purchased_at')
            ->limit(40)
            ->get();

        return response()->json(['purchases' => $purchases]);
    }

    public function storePurchase(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $validated = $request->validate([
            'store_id' => 'nullable|integer|exists:pantry_stores,id',
            'purchased_at' => 'nullable|date',
            'share_prices_with_community' => 'nullable|boolean',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:pantry_products,id',
            'items.*.brand' => 'nullable|string|max:100',
            'items.*.pricing_mode' => 'nullable|in:unit,weight',
            'items.*.purchased_weight_grams' => 'nullable|numeric|min:1|max:500000',
            'items.*.price_per_kg' => 'nullable|numeric|min:0|max:100000',
            'items.*.quantity' => 'nullable|numeric|min:0.01|max:100000',
            'items.*.unit_price' => 'nullable|numeric|min:0|max:100000',
            'items.*.total_price' => 'nullable|numeric|min:0|max:1000000',
            'items.*.stock_quantity_added' => 'nullable|numeric|min:0.01|max:100000',
            'items.*.stock_unit' => 'nullable|string|max:24',
            'items.*.portion_size_grams' => 'nullable|integer|min:1|max:50000',
            'items.*.location' => 'nullable|string|max:60',
            'items.*.add_to_stock' => 'nullable|boolean',
        ]);

        $purchase = $this->consumptionService->recordPurchase($household, $request->user(), $validated);

        return response()->json(['purchase' => $purchase], 201);
    }

    public function destroyPurchase(Request $request, int $id): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $purchase = PantryPurchase::query()
            ->where('household_id', $household->id)
            ->findOrFail($id);

        $purchase->delete();

        return response()->json(['message' => 'Registro de compra removido.']);
    }

    // =========================================================================
    // 6. LISTA DE COMPRAS & CHECKOUT
    // =========================================================================

    public function shoppingList(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $items = PantryShoppingItem::query()
            ->where('household_id', $household->id)
            ->with([
                'product.category',
                'pantryItem:id,product_id,current_quantity,stock_unit,portion_size_grams,location',
                'suggestedStore:id,name,type,city,state',
                'addedBy:id,name,username,avatar_url',
            ])
            ->orderBy('is_checked')
            ->latest('id')
            ->get();

        // Enriquece itens com melhor preço local recente quando ainda não têm estimativa
        $cheapest = $this->pricingService->getCheapestStoresForHousehold($household, 'local');
        $dealsByProduct = collect($cheapest['deals'])->keyBy('product_id');

        $enriched = $items->map(function (PantryShoppingItem $item) use ($dealsByProduct) {
            $arr = $item->toArray();
            $deal = $item->product_id ? $dealsByProduct->get($item->product_id) : null;
            $arr['best_deal'] = $deal;

            return $arr;
        });

        $estimatedTotal = $enriched
            ->where('is_checked', false)
            ->sum(function ($item) {
                $unitEst = $item['estimated_unit_price'] ?? $item['best_deal']['best_price'] ?? 0;

                return $unitEst * ($item['quantity'] ?? 1);
            });

        return response()->json([
            'items' => $enriched->values(),
            'pending_count' => $items->where('is_checked', false)->count(),
            'checked_count' => $items->where('is_checked', true)->count(),
            'estimated_total' => round((float) $estimatedTotal, 2),
        ]);
    }

    public function addShoppingItem(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $validated = $request->validate([
            'product_id' => 'nullable|integer|exists:pantry_products,id',
            'pantry_item_id' => 'nullable|integer|exists:pantry_items,id',
            'custom_name' => 'nullable|string|max:160',
            'quantity' => 'nullable|numeric|min:0.01|max:100000',
            'unit' => 'nullable|string|max:24',
            'suggested_store_id' => 'nullable|integer|exists:pantry_stores,id',
            'estimated_unit_price' => 'nullable|numeric|min:0|max:100000',
        ]);

        if (empty($validated['product_id']) && empty($validated['custom_name'])) {
            return response()->json(['message' => 'Informe um produto ou o nome do item.'], 422);
        }

        // Evita duplicata pendente do mesmo produto na lista
        if (! empty($validated['product_id'])) {
            $existing = PantryShoppingItem::query()
                ->where('household_id', $household->id)
                ->where('product_id', $validated['product_id'])
                ->where('is_checked', false)
                ->first();

            if ($existing) {
                return response()->json(['item' => $existing->load(['product.category', 'suggestedStore']), 'existed' => true]);
            }
        }

        $product = ! empty($validated['product_id']) ? PantryProduct::find($validated['product_id']) : null;
        $pantryItem = ! empty($validated['pantry_item_id'])
            ? PantryItem::where('household_id', $household->id)->find($validated['pantry_item_id'])
            : ($product ? PantryItem::where('household_id', $household->id)->where('product_id', $product->id)->first() : null);

        $item = PantryShoppingItem::create([
            'household_id' => $household->id,
            'product_id' => $product?->id,
            'pantry_item_id' => $pantryItem?->id,
            'custom_name' => $validated['custom_name'] ?? null,
            'quantity' => round((float) ($validated['quantity'] ?? 1), 3),
            'unit' => $validated['unit'] ?? $pantryItem?->stock_unit ?? $product?->default_stock_unit ?? 'un',
            'is_checked' => false,
            'suggested_store_id' => $validated['suggested_store_id'] ?? null,
            'estimated_unit_price' => $validated['estimated_unit_price'] ?? null,
            'added_by_user_id' => $request->user()->id,
        ]);

        return response()->json([
            'item' => $item->load(['product.category', 'pantryItem', 'suggestedStore']),
            'existed' => false,
        ], 201);
    }

    public function updateShoppingItem(Request $request, int $id): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $item = PantryShoppingItem::query()
            ->where('household_id', $household->id)
            ->findOrFail($id);

        $validated = $request->validate([
            'quantity' => 'sometimes|numeric|min:0.01|max:100000',
            'unit' => 'sometimes|string|max:24',
            'is_checked' => 'sometimes|boolean',
            'suggested_store_id' => 'nullable|integer|exists:pantry_stores,id',
            'estimated_unit_price' => 'nullable|numeric|min:0|max:100000',
            'custom_name' => 'nullable|string|max:160',
        ]);

        $item->update($validated);

        return response()->json(['item' => $item->fresh(['product.category', 'suggestedStore'])]);
    }

    public function destroyShoppingItem(Request $request, int $id): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $item = PantryShoppingItem::query()
            ->where('household_id', $household->id)
            ->findOrFail($id);

        $item->delete();

        return response()->json(['message' => 'Item removido da lista de compras.']);
    }

    /**
     * Converte itens marcados da lista de compras em uma compra oficial, repõe o estoque e remove-os da lista.
     */
    public function checkoutShoppingList(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $validated = $request->validate([
            'store_id' => 'nullable|integer|exists:pantry_stores,id',
            'purchased_at' => 'nullable|date',
            'share_prices_with_community' => 'nullable|boolean',
            'notes' => 'nullable|string|max:500',
            'shopping_item_ids' => 'nullable|array',
            'shopping_item_ids.*' => 'integer',
            'items' => 'required|array|min:1',
            'items.*.shopping_item_id' => 'nullable|integer',
            'items.*.product_id' => 'nullable|integer|exists:pantry_products,id',
            'items.*.new_product' => 'nullable|array',
            'items.*.new_product.name' => 'required_without:items.*.product_id|string|max:160',
            'items.*.new_product.brand' => 'nullable|string|max:100',
            'items.*.new_product.category_id' => 'nullable|integer|exists:pantry_categories,id',
            'items.*.new_product.pricing_mode' => 'nullable|in:unit,weight',
            'items.*.new_product.package_size' => 'nullable|numeric|min:0.001|max:100000',
            'items.*.new_product.package_unit' => 'nullable|in:g,kg,ml,L,un',
            'items.*.brand' => 'nullable|string|max:100',
            'items.*.pricing_mode' => 'nullable|in:unit,weight',
            'items.*.purchased_weight_grams' => 'nullable|numeric|min:1|max:500000',
            'items.*.price_per_kg' => 'nullable|numeric|min:0|max:100000',
            'items.*.quantity' => 'nullable|numeric|min:0.01|max:100000',
            'items.*.unit_price' => 'nullable|numeric|min:0|max:100000',
            'items.*.total_price' => 'nullable|numeric|min:0|max:1000000',
            'items.*.stock_quantity_added' => 'nullable|numeric|min:0.01|max:100000',
            'items.*.stock_unit' => 'nullable|string|max:24',
            'items.*.portion_size_grams' => 'nullable|integer|min:1|max:50000',
            'items.*.location' => 'nullable|string|max:60',
            'items.*.add_to_stock' => 'nullable|boolean',
        ]);

        return DB::transaction(function () use ($household, $request, $validated) {
            // Garante que itens extras sem product_id sejam criados (ou deduplicados) no catálogo automaticamente
            $resolvedItems = [];
            foreach ($validated['items'] as $row) {
                if (empty($row['product_id']) && ! empty($row['new_product']['name'])) {
                    $np = $row['new_product'];
                    $canonicalKey = PantryProduct::buildCanonicalKey(
                        $np['name'],
                        isset($np['package_size']) ? (float) $np['package_size'] : null,
                        $np['package_unit'] ?? null
                    );

                    $existing = PantryProduct::where('normalized_name', $canonicalKey)->first();
                    if ($existing) {
                        if (! empty($np['brand'])) {
                            $existing->addKnownBrand($np['brand']);
                        }
                        $row['product_id'] = $existing->id;
                    } else {
                        $cat = ! empty($np['category_id'])
                            ? PantryCategory::find($np['category_id'])
                            : PantryCategory::where('slug', 'outros')->first();
                        $pricingMode = $np['pricing_mode'] ?? $row['pricing_mode'] ?? $cat?->default_pricing_mode ?? 'unit';

                        $created = PantryProduct::create([
                            'name' => trim($np['name']),
                            'brand' => $np['brand'] ?? $row['brand'] ?? null,
                            'category_id' => $cat?->id,
                            'pricing_mode' => $pricingMode,
                            'default_stock_unit' => $row['stock_unit'] ?? ($pricingMode === 'weight' && $cat?->slug === 'carnes-aves' ? 'porção' : 'un'),
                            'default_portion_grams' => $row['portion_size_grams'] ?? ($cat?->slug === 'carnes-aves' ? 300 : null),
                            'package_size' => $np['package_size'] ?? null,
                            'package_unit' => $np['package_unit'] ?? null,
                            'created_by_user_id' => $request->user()->id,
                        ]);
                        $row['product_id'] = $created->id;
                    }
                }

                if (! empty($row['product_id'])) {
                    $resolvedItems[] = $row;
                }
            }

            $validated['items'] = $resolvedItems;
            $purchase = $this->consumptionService->recordPurchase($household, $request->user(), $validated);

            $idsToRemove = collect($validated['shopping_item_ids'] ?? [])
                ->merge(collect($validated['items'])->pluck('shopping_item_id')->filter())
                ->unique()
                ->values();

            if ($idsToRemove->isNotEmpty()) {
                PantryShoppingItem::query()
                    ->where('household_id', $household->id)
                    ->whereIn('id', $idsToRemove)
                    ->delete();
            } else {
                PantryShoppingItem::query()
                    ->where('household_id', $household->id)
                    ->where('is_checked', true)
                    ->delete();
            }

            return response()->json(['purchase' => $purchase], 201);
        });
    }

    // =========================================================================
    // 7. LEITURA DE NOTA FISCAL (OCR + QR CODE + LAYA AI)
    // =========================================================================

    public function receiptStatus(): JsonResponse
    {
        return response()->json($this->receiptService->getServiceStatus());
    }

    public function parseReceipt(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        $request->validate([
            'images' => 'nullable|array|max:5',
            'images.*' => 'file|image|max:10240',
            'image' => 'nullable|file|image|max:10240',
            'qr_url' => 'nullable|url|max:1000',
            'raw_text' => 'nullable|string|max:20000',
        ]);

        $files = [];
        if ($request->hasFile('images')) {
            $files = array_merge($files, $request->file('images'));
        }
        if ($request->hasFile('image')) {
            $files[] = $request->file('image');
        }

        $qrUrl = $request->input('qr_url');
        $rawText = $request->input('raw_text');

        if (empty($files) && empty($qrUrl) && empty($rawText)) {
            return response()->json([
                'message' => 'Envie ao menos uma foto do cupom fiscal, URL do QR Code ou texto da nota.',
            ], 422);
        }

        $result = $this->receiptService->parseAndMatchReceipt(
            $household,
            $files,
            $qrUrl,
            $rawText
        );

        return response()->json($result);
    }

    // =========================================================================
    // 8. INTELIGÊNCIA DE PREÇOS & ESTATÍSTICAS
    // =========================================================================

    public function productPrices(Request $request, int $productId): JsonResponse
    {
        $household = $this->resolveHousehold($request);
        $product = PantryProduct::findOrFail($productId);

        $stats = $this->pricingService->getProductPriceStats(
            $product,
            $household,
            $request->input('region_mode', 'local'),
            $request->input('city'),
            (int) $request->input('days', 180)
        );

        return response()->json($stats);
    }

    public function cheapestStores(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        return response()->json([
            'cheapest' => $this->pricingService->getCheapestStoresForHousehold(
                $household,
                $request->input('region_mode', 'local'),
                $request->input('city')
            ),
            'available_cities' => $this->pricingService->getAvailableCities(),
        ]);
    }

    public function spendingStats(Request $request): JsonResponse
    {
        $household = $this->resolveHousehold($request);

        return response()->json(
            $this->pricingService->getSpendingStats($household, (int) $request->input('months', 6))
        );
    }
}
