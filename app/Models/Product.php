<?php

namespace App\Models;

use App\Enums\ProductCategory;
use App\Enums\ProductSortMode;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * @property int $id
 * @property int $store_id
 * @property ProductCategory $category
 * @property string $name
 * @property string|null $section_heading
 * @property string $slug
 * @property string|null $description
 * @property array<int, string>|null $included_items
 * @property int $price_cents
 * @property bool $is_taxable
 * @property bool $is_required
 * @property int|null $per_unit_price_cents
 * @property string|null $per_unit_label
 * @property int|null $taxable_amount_cents
 * @property int|null $container_allowance_cents
 * @property int|null $urn_allowance_cents
 * @property int|null $keepsake_allowance_cents
 * @property bool $counts_toward_keepsake_allowance
 * @property bool $hide_options_below_allowance
 * @property string|null $image_path
 * @property bool $is_active
 * @property bool $is_family_provided
 * @property bool $is_away_from_home_protection
 * @property int $sort_order
 * @property bool $allow_multiple_quantity
 * @property bool $requires_engraving
 * @property-read PackageInclusion|null $pivot Set when loaded through a package's includedProducts.
 */
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    protected $fillable = [
        'store_id',
        'category',
        'name',
        'section_heading',
        'slug',
        'description',
        'included_items',
        'price_cents',
        'is_taxable',
        'is_required',
        'taxable_amount_cents',
        'container_allowance_cents',
        'urn_allowance_cents',
        'keepsake_allowance_cents',
        'counts_toward_keepsake_allowance',
        'hide_options_below_allowance',
        'per_unit_price_cents',
        'per_unit_label',
        'image_path',
        'is_active',
        'is_family_provided',
        'is_away_from_home_protection',
        'sort_order',
        'allow_multiple_quantity',
        'requires_engraving',
    ];

    protected function casts(): array
    {
        return [
            'category' => ProductCategory::class,
            'included_items' => 'array',
            'price_cents' => 'integer',
            'is_taxable' => 'boolean',
            'is_required' => 'boolean',
            'taxable_amount_cents' => 'integer',
            'container_allowance_cents' => 'integer',
            'urn_allowance_cents' => 'integer',
            'keepsake_allowance_cents' => 'integer',
            'counts_toward_keepsake_allowance' => 'boolean',
            'hide_options_below_allowance' => 'boolean',
            'per_unit_price_cents' => 'integer',
            'is_active' => 'boolean',
            'is_family_provided' => 'boolean',
            'is_away_from_home_protection' => 'boolean',
            'sort_order' => 'integer',
            'allow_multiple_quantity' => 'boolean',
            'requires_engraving' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('sort_order');
    }

    /**
     * For a package: the add-ons, services, and keepsakes it covers, with
     * how many of each are included in the package price.
     *
     * @return BelongsToMany<Product, $this, PackageInclusion>
     */
    public function includedProducts(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'package_included_products', 'package_id', 'product_id')
            ->using(PackageInclusion::class)
            ->withPivot('included_quantity', 'included_variant_id', 'covers_any_option')
            ->withTimestamps();
    }

    /**
     * For a package: the products the storefront doesn't offer while this
     * package is selected.
     *
     * @return BelongsToMany<Product, $this>
     */
    public function hiddenProducts(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'package_hidden_products', 'package_id', 'product_id')
            ->withTimestamps();
    }

    /**
     * For a package: everything it includes, the typed-in items alongside
     * the active products it covers (with their quantity when more than
     * one, or the option included for a choose-one item), in alphabetical order.
     *
     * @return array<int, string>
     */
    public function includedItemsList(): array
    {
        $includedProducts = $this->includedProducts
            ->where('is_active', true)
            ->reject(fn (Product $product) => $product->category === ProductCategory::Choice && $product->variants->isEmpty())
            ->map(fn (Product $product) => match (true) {
                $product->category === ProductCategory::Choice && $product->includedOption() !== null => "{$product->name} ({$product->includedOption()->name})",
                // With no option set, the family picks any one of them.
                $product->category === ProductCategory::Choice => "{$product->name} ({$product->variants->pluck('name')->join(', ', ' or ')})",
                $product->pivot->included_quantity === 0 => __(':name (service fee)', ['name' => $product->name]),
                $product->pivot->included_quantity > 1 => "{$product->name} ({$product->pivot->included_quantity})",
                default => $product->name,
            });

        return collect($this->included_items ?? [])
            ->concat($includedProducts)
            ->unique(fn (string $item) => mb_strtolower($item))
            ->sort(fn (string $first, string $second) => strnatcasecmp($first, $second))
            ->values()
            ->all();
    }

    /**
     * For a choose-one item loaded through a package's includedProducts: the
     * option the package includes, if it still exists.
     */
    public function includedOption(): ?ProductVariant
    {
        $variantId = $this->pivot?->included_variant_id;

        return $variantId ? $this->variants->firstWhere('id', $variantId) : null;
    }

    /**
     * An option's full price: the item's price plus the option's difference.
     */
    public function optionPriceCents(ProductVariant $option): int
    {
        return $this->price_cents + $option->price_delta_cents;
    }

    /**
     * For a package in a location-priced store: its price in each city it's
     * offered in.
     *
     * @return BelongsToMany<StoreLocation, $this, PackageLocationPrice>
     */
    public function locationPrices(): BelongsToMany
    {
        return $this->belongsToMany(StoreLocation::class, 'package_location_prices')
            ->using(PackageLocationPrice::class)
            ->withPivot('price_cents')
            ->withTimestamps();
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function active(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function ofCategory(Builder $query, ProductCategory $category): Builder
    {
        return $query->where('category', $category);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function orderedFor(Builder $query, ProductSortMode $mode): Builder
    {
        return match ($mode) {
            ProductSortMode::Name => $query->orderBy('name'),
            ProductSortMode::Price => $query->orderBy('price_cents')->orderBy('name')->orderBy('id'),
            ProductSortMode::Created => $query->orderBy('created_at')->orderBy('id'),
            ProductSortMode::Custom => $query->orderBy('sort_order'),
        };
    }

    /**
     * Whether a product (or order item) name is a store's pacemaker or
     * defibrillator removal charge. Stores name their own products, so this
     * goes by the words they all use rather than a setting.
     */
    public static function namesPacemakerCharge(?string $name): bool
    {
        return (bool) preg_match('/pacemaker|defibrillator/i', (string) $name);
    }

    public function priceInDollars(): string
    {
        return number_format($this->price_cents / 100, 2);
    }

    public function hasPerUnitPricing(): bool
    {
        return $this->per_unit_price_cents !== null;
    }

    /**
     * Human-readable price, e.g. "$250.00 + $15.00 per copy" for per-unit items.
     */
    public function priceLabel(): string
    {
        if (! $this->hasPerUnitPricing()) {
            return '$'.$this->priceInDollars();
        }

        $label = $this->per_unit_label ?: 'each';
        $unit = number_format($this->per_unit_price_cents / 100, 2);

        return $this->price_cents > 0
            ? '$'.$this->priceInDollars().' + $'.$unit.' '.($this->per_unit_label ? 'per '.$label : $label)
            : '$'.$unit.' '.($this->per_unit_label ? 'per '.$label : $label);
    }

    /**
     * Public URL for a stored product image path (as saved on this model,
     * or snapshotted onto a Cart line/order item), or null if there isn't
     * one. Centralized here since every one of those callers needs the same
     * "public" disk resolved the same way.
     */
    public static function imageUrlFor(?string $path): ?string
    {
        return $path ? Storage::disk('public')->url($path) : null;
    }

    public function imageUrl(): ?string
    {
        return static::imageUrlFor($this->image_path);
    }
}
