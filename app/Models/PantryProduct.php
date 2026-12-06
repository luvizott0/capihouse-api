<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class PantryProduct extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'normalized_name',
        'brand',
        'known_brands',
        'category_id',
        'barcode',
        'pricing_mode',
        'default_stock_unit',
        'default_portion_grams',
        'package_size',
        'package_unit',
        'created_by_user_id',
    ];

    protected $appends = [
        'package_label',
    ];

    protected function casts(): array
    {
        return [
            'known_brands' => 'array',
            'default_portion_grams' => 'integer',
            'package_size' => 'float',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $product) {
            [$cleanName, $size, $unit] = self::extractSizeFromName(
                $product->name,
                $product->package_size,
                $product->package_unit
            );

            $product->name = $cleanName;
            $product->package_size = $size;
            $product->package_unit = $unit;
            $product->normalized_name = self::buildCanonicalKey($cleanName, $size, $unit);

            // Garante que a marca padrão também esteja na lista de variantes conhecidas
            $brands = collect($product->known_brands ?? []);
            if ($product->brand && trim($product->brand) !== '') {
                $brandTrim = trim($product->brand);
                $product->brand = $brandTrim;
                $exists = $brands->contains(fn ($b) => Str::lower($b) === Str::lower($brandTrim));
                if (! $exists) {
                    $brands->push($brandTrim);
                }
            }
            $product->known_brands = $brands->values()->all();
        });
    }

    /**
     * Extrai tamanho/peso do nome caso o usuário digite ex: "Café 500g" ou "Café 1kg" sem preencher os campos separados.
     *
     * @return array{0: string, 1: float|null, 2: string|null}
     */
    public static function extractSizeFromName(string $name, ?float $packageSize = null, ?string $packageUnit = null): array
    {
        $cleanName = trim(preg_replace('/\s+/', ' ', $name) ?? $name);

        if ($packageSize && $packageSize > 0 && $packageUnit) {
            $unit = self::canonicalDisplayUnit($packageUnit);
            // Evita redundância no nome se o usuário colocou "500g" no nome E nos campos
            $pattern = '/\s+'.preg_quote((string) rtrim(rtrim(number_format($packageSize, 3, '.', ''), '0'), '.'), '/').'\s*'.preg_quote($unit, '/').'$/i';
            $stripped = trim(preg_replace($pattern, '', $cleanName) ?? $cleanName);

            return [$stripped !== '' ? $stripped : $cleanName, (float) $packageSize, $unit];
        }

        if (preg_match('/^(.+?)\s+(\d+(?:[.,]\d+)?)\s*(kg|g|ml|l)\b$/i', $cleanName, $matches)) {
            $base = trim($matches[1]);
            $num = (float) str_replace(',', '.', $matches[2]);
            $unit = self::canonicalDisplayUnit($matches[3]);
            if ($base !== '' && $num > 0) {
                return [$base, $num, $unit];
            }
        }

        return [$cleanName, $packageSize, $packageUnit ? self::canonicalDisplayUnit($packageUnit) : null];
    }

    public static function canonicalDisplayUnit(string $unit): string
    {
        $low = strtolower(trim($unit));

        return match ($low) {
            'l' => 'L',
            'kg' => 'kg',
            'g' => 'g',
            'ml' => 'ml',
            'un' => 'un',
            default => $low,
        };
    }

    /**
     * Chave canônica de deduplicação: nome base + tamanho normalizado (sem marca!).
     * Ex: "Café 500g" -> "cafe|500g", "Café 1kg" e "Café 1000g" -> "cafe|1000g".
     */
    public static function buildCanonicalKey(string $name, ?float $packageSize = null, ?string $packageUnit = null): string
    {
        [$cleanName, $size, $unit] = self::extractSizeFromName($name, $packageSize, $packageUnit);

        $base = Str::of($cleanName)
            ->ascii()
            ->lower()
            ->replaceMatches('/\s+/', ' ')
            ->trim()
            ->toString();

        if (! $size || $size <= 0 || ! $unit) {
            return $base;
        }

        $lowUnit = strtolower($unit);
        $baseSize = $size;
        $baseUnit = $lowUnit;

        if ($lowUnit === 'kg') {
            $baseSize = $size * 1000;
            $baseUnit = 'g';
        } elseif ($lowUnit === 'l') {
            $baseSize = $size * 1000;
            $baseUnit = 'ml';
        }

        $formattedNum = rtrim(rtrim(number_format($baseSize, 3, '.', ''), '0'), '.');

        return "{$base}|{$formattedNum}{$baseUnit}";
    }

    public static function normalizeName(string $name, ?string $brand = null): string
    {
        return self::buildCanonicalKey($name);
    }

    public function getPackageLabelAttribute(): ?string
    {
        if (! $this->package_size || ! $this->package_unit) {
            return null;
        }

        $num = rtrim(rtrim(number_format((float) $this->package_size, 3, ',', ''), '0'), ',');

        return $num.$this->package_unit;
    }

    public function addKnownBrand(?string $brand): void
    {
        $trimmed = $brand ? trim($brand) : '';
        if ($trimmed === '') {
            return;
        }

        $brands = collect($this->known_brands ?? []);
        $exists = $brands->contains(fn ($b) => Str::lower((string) $b) === Str::lower($trimmed));
        if (! $exists) {
            $brands->push($trimmed);
            $this->known_brands = $brands->values()->all();
            if (! $this->brand) {
                $this->brand = $trimmed;
            }
            $this->save();
        }
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(PantryCategory::class, 'category_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function pantryItems(): HasMany
    {
        return $this->hasMany(PantryItem::class, 'product_id');
    }

    public function purchaseItems(): HasMany
    {
        return $this->hasMany(PantryPurchaseItem::class, 'product_id');
    }
}
