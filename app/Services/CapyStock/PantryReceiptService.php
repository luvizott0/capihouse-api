<?php

namespace App\Services\CapyStock;

use App\Models\PantryCategory;
use App\Models\PantryHousehold;
use App\Models\PantryProduct;
use App\Models\PantryShoppingItem;
use App\Models\PantryStore;
use App\Services\AI\LayaAiService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PantryReceiptService
{
    public function __construct(
        private readonly LayaAiService $laya,
        private readonly PantryHouseholdService $householdService,
    ) {}

    public function getServiceStatus(): array
    {
        $ocrUrl = config('services.capystock_ocr.url');
        $ocrAvailable = false;

        if ($ocrUrl) {
            try {
                $resp = Http::timeout(3)->get($ocrUrl.'/healthz');
                $ocrAvailable = $resp->successful();
            } catch (\Throwable) {
                $ocrAvailable = false;
            }
        }

        return [
            'ocr' => [
                'available' => $ocrAvailable,
                'url' => $ocrUrl,
            ],
            'laya' => $this->laya->health(),
        ];
    }

    /**
     * Processa fotos (ou QR URL / texto bruto) de cupom fiscal e cruza com a Lista de Compras e o catálogo.
     *
     * @param  array<int, UploadedFile>  $images
     * @return array<string, mixed>
     */
    public function parseAndMatchReceipt(
        PantryHousehold $household,
        array $images = [],
        ?string $qrUrl = null,
        ?string $rawText = null
    ): array {
        $this->householdService->ensureCategoriesSeeded();

        $extracted = $this->extractFromOcrService($images, $qrUrl, $rawText);
        $rawItems = $extracted['items'] ?? [];

        // 1. Tenta casar o estabelecimento detectado com os já cadastrados (priorizando a cidade da casa)
        $matchedStore = $this->matchStore(
            $extracted['store_name'] ?? null,
            $extracted['city'] ?? $household->city
        );

        // 2. Carrega lista de compras pendente, catálogo de produtos e categorias
        $shoppingItems = PantryShoppingItem::query()
            ->where('household_id', $household->id)
            ->with(['product.category', 'pantryItem'])
            ->get();

        $catalogProducts = PantryProduct::query()->with('category')->get();
        $categories = PantryCategory::query()->orderBy('sort_order')->get();

        $layaUsed = false;
        $matchedShoppingIds = [];
        $matchedShoppingResults = [];
        $extraResults = [];

        foreach ($rawItems as $index => $rawItem) {
            $cleanName = trim((string) ($rawItem['clean_name'] ?? $rawItem['raw_name'] ?? ''));
            if ($cleanName === '') {
                continue;
            }

            $pkgSize = isset($rawItem['package_size']) && $rawItem['package_size'] !== null ? (float) $rawItem['package_size'] : null;
            $pkgUnit = isset($rawItem['package_unit']) ? (string) $rawItem['package_unit'] : null;
            $pricingMode = ($rawItem['pricing_mode'] ?? 'unit') === 'weight' ? 'weight' : 'unit';

            // A) Tenta fazer match com algum item ainda não casado da Lista de Compras
            $remainingShopping = $shoppingItems->reject(fn ($si) => in_array($si->id, $matchedShoppingIds, true))->values();
            [$matchedShopping, $matchConfidence, $usedLayaForShopping] = $this->matchAgainstShoppingList(
                $cleanName,
                (string) ($rawItem['raw_name'] ?? $cleanName),
                $remainingShopping
            );
            $layaUsed = $layaUsed || $usedLayaForShopping;

            // B) Tenta casar com produto existente no catálogo (se não veio da lista ou lista era custom_name)
            $matchedProduct = $matchedShopping?->product;
            if (! $matchedProduct) {
                [$matchedProduct, $usedLayaForCatalog] = $this->matchAgainstCatalog(
                    $cleanName,
                    $pkgSize,
                    $pkgUnit,
                    $catalogProducts
                );
                $layaUsed = $layaUsed || $usedLayaForCatalog;
            }

            // C) Classifica categoria para itens novos/extras
            $suggestedCategory = $matchedProduct?->category;
            if (! $suggestedCategory) {
                [$suggestedCategory, $usedLayaForCat] = $this->classifyCategory($cleanName, $categories);
                $layaUsed = $layaUsed || $usedLayaForCat;
            }

            // D) Define unidade e porção sugerida no estoque
            $isMeat = $suggestedCategory?->slug === 'carnes-aves';
            $defaultStockUnit = $matchedShopping?->unit
                ?? $matchedShopping?->pantryItem?->stock_unit
                ?? $matchedProduct?->default_stock_unit
                ?? ($pricingMode === 'weight' ? ($isMeat ? 'porção' : 'un') : 'un');

            $portionGrams = $matchedShopping?->pantryItem?->portion_size_grams
                ?? $matchedProduct?->default_portion_grams
                ?? ($defaultStockUnit === 'porção' ? 300 : null);

            $weightGrams = $pricingMode === 'weight' ? (int) ($rawItem['purchased_weight_grams'] ?? 500) : null;
            $stockQtyAdded = $pricingMode === 'weight'
                ? ($defaultStockUnit === 'porção' && $portionGrams ? max(1, round($weightGrams / $portionGrams, 1)) : 1)
                : max(0.1, (float) ($rawItem['quantity'] ?? 1));

            $normalizedRow = [
                'temp_id' => 'rcp-'.$index,
                'raw_name' => $rawItem['raw_name'] ?? $cleanName,
                'clean_name' => $cleanName,
                'brand' => $this->extractKnownBrand($cleanName, $matchedProduct),
                'package_size' => $matchedProduct?->package_size ?? $pkgSize,
                'package_unit' => $matchedProduct?->package_unit ?? $pkgUnit,
                'pricing_mode' => $pricingMode,
                'quantity' => (float) ($rawItem['quantity'] ?? 1),
                'unit_price' => round((float) ($rawItem['unit_price'] ?? 0), 2),
                'total_price' => round((float) ($rawItem['total_price'] ?? 0), 2),
                'purchased_weight_grams' => $weightGrams,
                'price_per_kg' => $pricingMode === 'weight' ? round((float) ($rawItem['price_per_kg'] ?? $rawItem['unit_price'] ?? 0), 2) : null,
                'stock_unit' => $defaultStockUnit,
                'stock_quantity_added' => $stockQtyAdded,
                'portion_size_grams' => $portionGrams,
                'product_id' => $matchedProduct?->id,
                'product' => $matchedProduct,
                'category_id' => $suggestedCategory?->id,
                'category_name' => $suggestedCategory?->name ?? 'Outros',
                'shopping_item_id' => $matchedShopping?->id,
                'shopping_item_name' => $matchedShopping ? ($matchedShopping->product?->name ?? $matchedShopping->custom_name) : null,
                'match_confidence' => $matchConfidence,
                'included' => true,
            ];

            if ($matchedShopping) {
                $matchedShoppingIds[] = $matchedShopping->id;
                $matchedShoppingResults[] = $normalizedRow;
            } else {
                $extraResults[] = $normalizedRow;
            }
        }

        $unmatchedShopping = $shoppingItems
            ->reject(fn ($si) => in_array($si->id, $matchedShoppingIds, true))
            ->values()
            ->map(fn (PantryShoppingItem $si) => [
                'id' => $si->id,
                'name' => $si->product?->name ?? $si->custom_name,
                'quantity' => $si->quantity,
                'unit' => $si->unit,
            ])
            ->all();

        return [
            'source' => $extracted['source'] ?? 'ocr',
            'laya_used' => $layaUsed,
            'store' => [
                'matched_store' => $matchedStore,
                'detected_name' => $extracted['store_name'] ?? null,
                'detected_city' => $extracted['city'] ?? $household->city,
                'detected_state' => $extracted['state'] ?? $household->state,
            ],
            'purchased_at' => $extracted['purchased_at'] ?? now()->format('Y-m-d'),
            'total_amount' => round((float) ($extracted['total_amount'] ?? 0), 2),
            'matched_shopping_items' => $matchedShoppingResults,
            'extra_items' => $extraResults,
            'unmatched_shopping_items' => $unmatchedShopping,
        ];
    }

    /**
     * Chama o microserviço Python capystock-ocr (ou usa fallback PHP para texto bruto).
     *
     * @param  array<int, UploadedFile>  $images
     * @return array<string, mixed>
     */
    private function extractFromOcrService(array $images, ?string $qrUrl, ?string $rawText): array
    {
        $ocrUrl = config('services.capystock_ocr.url');

        if ($ocrUrl) {
            try {
                $http = Http::timeout((int) config('services.capystock_ocr.timeout', 30));

                if (! empty($images)) {
                    foreach ($images as $idx => $file) {
                        $http = $http->attach(
                            'files',
                            file_get_contents($file->getRealPath()),
                            $file->getClientOriginalName() ?: "receipt_{$idx}.jpg"
                        );
                    }
                    $payload = [];
                    if ($qrUrl) {
                        $payload['qr_url'] = $qrUrl;
                    }
                    $response = $http->post($ocrUrl.'/parse', $payload);
                } else {
                    $response = $http->asForm()->post($ocrUrl.'/parse', array_filter([
                        'qr_url' => $qrUrl,
                        'raw_text' => $rawText,
                    ]));
                }

                if ($response->successful() && is_array($response->json())) {
                    return $response->json();
                }
            } catch (\Throwable $e) {
                if (! $rawText) {
                    abort(503, 'Serviço de leitura de notas (capystock-ocr) indisponível no momento. Verifique se o container capystock-ocr está ativo.');
                }
            }
        }

        // Fallback em PHP puro caso raw_text tenha sido enviado e o serviço OCR não esteja rodando
        if ($rawText) {
            return $this->parseRawTextFallback($rawText);
        }

        abort(503, 'Serviço capystock-ocr não configurado.');
    }

    /**
     * Fallback simples para texto colado quando o container Python não está ativo no dev local.
     */
    private function parseRawTextFallback(string $rawText): array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $rawText) ?: [])));
        $items = [];

        foreach ($lines as $line) {
            if (preg_match('/^(.+?)\s+(\d+(?:[.,]\d{1,3})?)\s*(KG|G|UN|PCT|L|ML)?\s*[xX\*]\s*R?\$?\s*(\d+[.,]\d{2})(?:\s*=?\s*R?\$?\s*(\d+[.,]\d{2}))?/i', $line, $m)) {
                $name = trim(preg_replace('/^\d{1,3}\s+/', '', $m[1]) ?? $m[1]);
                $qty = (float) str_replace(',', '.', $m[2]);
                $unit = strtoupper($m[3] ?: 'UN');
                $unitPrice = (float) str_replace(',', '.', $m[4]);
                $total = isset($m[5]) && $m[5] !== '' ? (float) str_replace(',', '.', $m[5]) : round($qty * $unitPrice, 2);
                $isWeight = in_array($unit, ['KG', 'G'], true);

                $items[] = [
                    'raw_name' => $name,
                    'clean_name' => $name,
                    'pricing_mode' => $isWeight ? 'weight' : 'unit',
                    'quantity' => $qty,
                    'unit' => strtolower($unit),
                    'unit_price' => $unitPrice,
                    'total_price' => $total,
                    'purchased_weight_grams' => $isWeight ? ($unit === 'KG' ? (int) round($qty * 1000) : (int) round($qty)) : null,
                    'price_per_kg' => $isWeight ? $unitPrice : null,
                ];
            }
        }

        return [
            'source' => 'text_fallback',
            'store_name' => null,
            'city' => null,
            'state' => null,
            'purchased_at' => now()->format('Y-m-d'),
            'total_amount' => round(collect($items)->sum('total_price'), 2),
            'items' => $items,
        ];
    }

    private function matchStore(?string $detectedName, ?string $city): ?PantryStore
    {
        if (! $detectedName || trim($detectedName) === '') {
            return null;
        }

        $normDetected = Str::of($detectedName)->ascii()->lower()->toString();
        $stores = PantryStore::query()->get();

        $best = null;
        $bestScore = 0.0;

        foreach ($stores as $store) {
            $normStore = Str::of($store->name)->ascii()->lower()->toString();
            $score = $this->tokenSimilarity($normDetected, $normStore);

            if ($city && $store->city && Str::lower($city) === Str::lower($store->city)) {
                $score += 0.15;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $store;
            }
        }

        return $bestScore >= 0.55 ? $best : null;
    }

    /**
     * Faz o match de um item da nota fiscal contra os itens pendentes da Lista de Compras.
     * Usa similaridade rápida + confirmação via Laya AI quando habilitado.
     *
     * @return array{0: PantryShoppingItem|null, 1: float, 2: bool}
     */
    private function matchAgainstShoppingList(string $cleanName, string $rawName, Collection $shoppingItems): array
    {
        if ($shoppingItems->isEmpty()) {
            return [null, 0.0, false];
        }

        $scored = $shoppingItems->map(function (PantryShoppingItem $si) use ($cleanName) {
            $targetName = $si->product?->name ?? $si->custom_name ?? '';
            $score = $this->tokenSimilarity($cleanName, $targetName);

            return ['item' => $si, 'name' => $targetName, 'score' => $score];
        })->sortByDesc('score')->values();

        // Match muito forte direto (ex: "Café Torrado" vs "Café Torrado")
        $top = $scored->first();
        if ($top && $top['score'] >= 0.85) {
            return [$top['item'], round($top['score'], 2), false];
        }

        // Quando Laya AI está habilitado, envia os top candidatos (até 8) + opção "none" para decisão semântica!
        if ($this->laya->isEnabled()) {
            $candidates = $scored->take(8);
            $criteria = ['none' => 'Nenhum item da lista corresponde a este produto da nota fiscal'];
            foreach ($candidates as $cand) {
                $criteria['item_'.$cand['item']->id] = "Item da lista de compras: {$cand['name']}";
            }

            $decision = $this->laya->choose(
                "Produto lido na nota fiscal: {$cleanName} (original no cupom: {$rawName})",
                'Qual item da lista de compras do usuário corresponde a este produto comprado na nota fiscal?',
                $criteria
            );

            if ($decision) {
                if ($decision['choice'] !== 'none' && $decision['confidence'] >= 0.55) {
                    $matchedId = (int) str_replace('item_', '', $decision['choice']);
                    $found = $shoppingItems->firstWhere('id', $matchedId);
                    if ($found) {
                        return [$found, round($decision['confidence'], 2), true];
                    }
                }

                return [null, 0.0, true];
            }
        }

        // Fallback heurístico se Laya estiver desativado
        if ($top && $top['score'] >= 0.52) {
            return [$top['item'], round($top['score'], 2), false];
        }

        return [null, 0.0, false];
    }

    /**
     * Faz o match de um item contra o catálogo colaborativo existente (evitando duplicatas!).
     *
     * @return array{0: PantryProduct|null, 1: bool}
     */
    private function matchAgainstCatalog(string $cleanName, ?float $pkgSize, ?string $pkgUnit, Collection $catalog): array
    {
        if ($catalog->isEmpty()) {
            return [null, false];
        }

        // 1. Chave canônica exata (nome + tamanho normalizado)
        $canonical = PantryProduct::buildCanonicalKey($cleanName, $pkgSize, $pkgUnit);
        $exact = $catalog->firstWhere('normalized_name', $canonical);
        if ($exact) {
            return [$exact, false];
        }

        // 2. Similaridade textual (só aceita se tamanho compatível quando ambos têm tamanho!)
        $scored = $catalog->map(function (PantryProduct $p) use ($cleanName, $pkgSize, $pkgUnit) {
            if ($pkgSize && $p->package_size && $pkgUnit && $p->package_unit) {
                $keyA = PantryProduct::buildCanonicalKey('x', $pkgSize, $pkgUnit);
                $keyB = PantryProduct::buildCanonicalKey('x', $p->package_size, $p->package_unit);
                if ($keyA !== $keyB) {
                    return ['product' => $p, 'score' => 0.0];
                }
            }

            return ['product' => $p, 'score' => $this->tokenSimilarity($cleanName, $p->name)];
        })->filter(fn ($r) => $r['score'] >= 0.45)->sortByDesc('score')->values();

        if ($scored->isEmpty()) {
            return [null, false];
        }

        $top = $scored->first();
        if ($top['score'] >= 0.82) {
            return [$top['product'], false];
        }

        if ($this->laya->isEnabled()) {
            $criteria = ['new_product' => 'É um produto diferente e deve ser cadastrado como novo'];
            foreach ($scored->take(6) as $cand) {
                $label = $cand['product']->name.($cand['product']->package_label ? " ({$cand['product']->package_label})" : '');
                $criteria['prod_'.$cand['product']->id] = "Produto já cadastrado: {$label}";
            }

            $decision = $this->laya->choose(
                "Item do cupom: {$cleanName}".($pkgSize && $pkgUnit ? " ({$pkgSize}{$pkgUnit})" : ''),
                'Este item da nota fiscal é o mesmo produto de algum item já existente no catálogo?',
                $criteria
            );

            if ($decision) {
                if ($decision['choice'] !== 'new_product' && $decision['confidence'] >= 0.65) {
                    $prodId = (int) str_replace('prod_', '', $decision['choice']);

                    return [$catalog->firstWhere('id', $prodId), true];
                }

                return [null, true];
            }
        }

        return $top['score'] >= 0.68 ? [$top['product'], false] : [null, false];
    }

    /**
     * Classifica a categoria de um item extra usando Laya AI (com fallback por palavras-chave).
     *
     * @return array{0: PantryCategory|null, 1: bool}
     */
    private function classifyCategory(string $cleanName, Collection $categories): array
    {
        if ($categories->isEmpty()) {
            return [null, false];
        }

        if ($this->laya->isEnabled()) {
            $criteria = [];
            foreach ($categories as $cat) {
                $criteria[$cat->slug] = "Categoria {$cat->name}";
            }

            $decision = $this->laya->choose(
                "Produto de supermercado ou farmácia: {$cleanName}",
                'Em qual categoria doméstica este produto se encaixa melhor?',
                $criteria
            );

            if ($decision && $decision['confidence'] >= 0.45) {
                $matched = $categories->firstWhere('slug', $decision['choice']);
                if ($matched) {
                    return [$matched, true];
                }
            }
        }

        // Fallback leve por palavras-chave
        $norm = Str::of($cleanName)->ascii()->lower()->toString();
        $rules = [
            'hortifruti' => ['tomate', 'cebola', 'batata', 'banana', 'maca', 'alface', 'cenoura', 'limao', 'laranja', 'abacaxi', 'alho', 'fruta', 'legume'],
            'carnes-aves' => ['patinho', 'frango', 'peito', 'carne', 'acem', 'alcatra', 'file', 'bovina', 'suina', 'linguica', 'salsicha', 'bacon'],
            'laticinios-frios' => ['leite', 'queijo', 'mussarela', 'manteiga', 'requeijao', 'iogurte', 'presunto', 'nata', 'creme de leite'],
            'bebidas' => ['refrigerante', 'suco', 'agua', 'cerveja', 'vinho', 'cha', 'energetico', 'coca', 'guarana'],
            'padaria' => ['pao', 'bolo', 'croissant', 'bisnaguinha', 'torrada'],
            'limpeza' => ['detergente', 'sabao', 'amaciante', 'desinfetante', 'agua sanitaria', 'esponja', 'multiuso', 'limpa'],
            'higiene-pessoal' => ['sabonete', 'shampoo', 'condicionador', 'papel higienico', 'creme dental', 'escova', 'desodorante', 'absorvente'],
            'farmacia' => ['dipirona', 'paracetamol', 'ibuprofeno', 'remedio', 'comprimido', 'vitamina', 'curativo', 'alcool', 'dorflex'],
            'pet' => ['racao', 'petisco', 'areia', 'sache'],
        ];

        foreach ($rules as $slug => $keywords) {
            foreach ($keywords as $kw) {
                if (str_contains($norm, $kw)) {
                    $cat = $categories->firstWhere('slug', $slug);
                    if ($cat) {
                        return [$cat, false];
                    }
                }
            }
        }

        return [$categories->firstWhere('slug', 'mercearia') ?? $categories->first(), false];
    }

    private function extractKnownBrand(string $cleanName, ?PantryProduct $product): ?string
    {
        if (! $product || empty($product->known_brands)) {
            return null;
        }

        $norm = Str::of($cleanName)->ascii()->lower()->toString();
        foreach ($product->known_brands as $brand) {
            $bNorm = Str::of((string) $brand)->ascii()->lower()->toString();
            if ($bNorm !== '' && str_contains($norm, $bNorm)) {
                return (string) $brand;
            }
        }

        return null;
    }

    private function tokenSimilarity(string $a, string $b): float
    {
        $na = Str::of($a)->ascii()->lower()->replaceMatches('/[^a-z0-9\s]/', ' ')->replaceMatches('/\s+/', ' ')->trim()->toString();
        $nb = Str::of($b)->ascii()->lower()->replaceMatches('/[^a-z0-9\s]/', ' ')->replaceMatches('/\s+/', ' ')->trim()->toString();

        if ($na === '' || $nb === '') {
            return 0.0;
        }
        if ($na === $nb) {
            return 1.0;
        }
        if (str_contains($na, $nb) || str_contains($nb, $na)) {
            return 0.86;
        }

        $tokensA = array_values(array_filter(explode(' ', $na), fn ($t) => strlen($t) >= 2));
        $tokensB = array_values(array_filter(explode(' ', $nb), fn ($t) => strlen($t) >= 2));
        if (empty($tokensA) || empty($tokensB)) {
            return 0.0;
        }

        $matches = 0;
        foreach ($tokensA as $ta) {
            foreach ($tokensB as $tb) {
                if ($ta === $tb || (strlen($ta) >= 3 && strlen($tb) >= 3 && (str_starts_with($tb, $ta) || str_starts_with($ta, $tb)))) {
                    $matches++;
                    break;
                }
            }
        }

        $jaccard = $matches / max(count($tokensA), count($tokensB));
        similar_text($na, $nb, $percent);

        return max($jaccard, ($percent / 100) * 0.85);
    }
}
