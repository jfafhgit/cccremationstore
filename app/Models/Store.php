<?php

namespace App\Models;

use App\Enums\CatalogCopyStatus;
use App\Enums\PlatformFeeModel;
use App\Enums\ProductCategory;
use App\Enums\ProductSortMode;
use App\Enums\StorePath;
use App\Enums\StoreSaleType;
use App\Enums\StoreStatus;
use App\Enums\StoreUserRole;
use App\Enums\StripeMode;
use App\Services\BrandPalette;
use Database\Factories\StoreFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Storage;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property StoreStatus $status
 * @property StripeMode $stripe_mode
 * @property CatalogCopyStatus|null $catalog_copy_status
 * @property StoreSaleType $sale_type
 * @property StorePath $checkout_path
 * @property bool $requires_container
 * @property bool $requires_urn
 * @property bool $requires_urn_vault
 * @property bool $preselect_container
 * @property bool $preselect_urn
 * @property bool $preselect_urn_vault
 * @property bool $offers_family_provided_container
 * @property bool $offers_family_provided_urn
 * @property bool $charges_for_family_provided_urn
 * @property int $family_provided_urn_price_cents
 * @property bool $shows_family_provided_urn_sixth
 * @property bool $offers_away_from_home_protection
 * @property int $away_from_home_protection_price_cents
 * @property bool $preselect_away_from_home_protection
 * @property bool $suggests_package_savings
 * @property bool $location_pricing_enabled
 * @property string|null $contact_name
 * @property string|null $contact_email
 * @property string|null $contact_phone
 * @property string|null $general_email
 * @property string|null $website_url
 * @property string $timezone
 * @property string|null $brand_primary_color
 * @property string|null $brand_logo_path
 * @property string|null $general_price_list_path
 * @property string|null $vital_statistics_url
 * @property int $platform_fee_bps
 * @property PlatformFeeModel $platform_fee_model
 * @property int $platform_fee_flat_cents
 * @property int $subscription_monthly_cents
 * @property string|null $stripe_customer_id
 * @property string|null $stripe_subscription_id
 * @property string|null $subscription_status
 * @property int $tax_rate_bps
 * @property bool $processing_fee_enabled
 * @property int $processing_fee_bps
 * @property array<string, mixed>|null $settings
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class Store extends Model
{
    /** @use HasFactory<StoreFactory> */
    use HasFactory, SoftDeletes;

    public const BRAND_COLOR_PATTERN = '/^#[0-9a-fA-F]{6}$/';

    protected $attributes = [
        'stripe_mode' => 'test',
        'sale_type' => 'at_need',
        'checkout_path' => 'packages',
        'requires_container' => false,
        'requires_urn' => false,
        'requires_urn_vault' => false,
        'preselect_container' => false,
        'preselect_urn' => false,
        'preselect_urn_vault' => false,
        'offers_family_provided_container' => false,
        'offers_family_provided_urn' => false,
        'charges_for_family_provided_urn' => false,
        'family_provided_urn_price_cents' => 0,
        'shows_family_provided_urn_sixth' => false,
        'offers_away_from_home_protection' => false,
        'away_from_home_protection_price_cents' => 0,
        'preselect_away_from_home_protection' => false,
        'suggests_package_savings' => false,
        'location_pricing_enabled' => false,
        'processing_fee_enabled' => false,
        'processing_fee_bps' => 350,
        'platform_fee_model' => 'percentage',
        'platform_fee_flat_cents' => 0,
        'subscription_monthly_cents' => 0,
    ];

    protected $fillable = [
        'name',
        'slug',
        'status',
        'sale_type',
        'checkout_path',
        'requires_container',
        'requires_urn',
        'requires_urn_vault',
        'preselect_container',
        'preselect_urn',
        'preselect_urn_vault',
        'offers_family_provided_container',
        'offers_family_provided_urn',
        'charges_for_family_provided_urn',
        'family_provided_urn_price_cents',
        'shows_family_provided_urn_sixth',
        'offers_away_from_home_protection',
        'away_from_home_protection_price_cents',
        'preselect_away_from_home_protection',
        'suggests_package_savings',
        'location_pricing_enabled',
        'contact_name',
        'contact_email',
        'contact_phone',
        'general_email',
        'website_url',
        'timezone',
        'brand_primary_color',
        'brand_logo_path',
        'general_price_list_path',
        'vital_statistics_url',
        'catalog_copy_status',
        'platform_fee_bps',
        'platform_fee_model',
        'platform_fee_flat_cents',
        'subscription_monthly_cents',
        'tax_rate_bps',
        'processing_fee_enabled',
        'processing_fee_bps',
        'settings',
    ];

    protected function casts(): array
    {
        return [
            'status' => StoreStatus::class,
            'stripe_mode' => StripeMode::class,
            'catalog_copy_status' => CatalogCopyStatus::class,
            'sale_type' => StoreSaleType::class,
            'checkout_path' => StorePath::class,
            'requires_container' => 'boolean',
            'requires_urn' => 'boolean',
            'requires_urn_vault' => 'boolean',
            'preselect_container' => 'boolean',
            'preselect_urn' => 'boolean',
            'preselect_urn_vault' => 'boolean',
            'offers_family_provided_container' => 'boolean',
            'offers_family_provided_urn' => 'boolean',
            'charges_for_family_provided_urn' => 'boolean',
            'family_provided_urn_price_cents' => 'integer',
            'shows_family_provided_urn_sixth' => 'boolean',
            'offers_away_from_home_protection' => 'boolean',
            'away_from_home_protection_price_cents' => 'integer',
            'preselect_away_from_home_protection' => 'boolean',
            'suggests_package_savings' => 'boolean',
            'location_pricing_enabled' => 'boolean',
            'platform_fee_bps' => 'integer',
            'platform_fee_model' => PlatformFeeModel::class,
            'platform_fee_flat_cents' => 'integer',
            'subscription_monthly_cents' => 'integer',
            'tax_rate_bps' => 'integer',
            'processing_fee_enabled' => 'boolean',
            'processing_fee_bps' => 'integer',
            'settings' => 'array',
        ];
    }

    /**
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Create or show the "family provided" container / urn products when the
     * store offers them, and hide them when it doesn't. They're kept rather
     * than deleted so past orders still point at them. The urn's price and
     * description follow the store's family provided urn charge.
     */
    public function syncFamilyProvidedProducts(): void
    {
        $urnDescription = 'This urn must be brought to the facility by the family before cremation. If you have questions about the suitability, please contact our office.';

        $options = [
            ProductCategory::Container->value => [
                'offered' => $this->offers_family_provided_container,
                'name' => 'Family Provided Cremation Container',
                'description' => 'This container must be brought to the facility by the family before cremation and meet the same requirements as the minimum alternative container.',
                'price_cents' => 0,
            ],
            ProductCategory::Urn->value => [
                'offered' => $this->offers_family_provided_urn,
                'name' => 'Family Provided Urn',
                'description' => $this->chargesForFamilyProvidedUrn()
                    ? $urnDescription.' The charge is for the processing, placement, and care of the cremated remains into the urn.'
                    : $urnDescription,
                'price_cents' => $this->chargesForFamilyProvidedUrn() ? $this->family_provided_urn_price_cents : 0,
            ],
        ];

        foreach ($options as $category => $option) {
            $product = $this->products()->where('is_family_provided', true)->where('category', $category)->first();

            if ($product) {
                $product->update([
                    'is_active' => $option['offered'],
                    'description' => $option['description'],
                    'price_cents' => $option['price_cents'],
                ]);
            } elseif ($option['offered']) {
                $this->products()->create([
                    'category' => $category,
                    'name' => $option['name'],
                    'slug' => str($option['name'])->slug().'-'.str()->random(4),
                    'description' => $option['description'],
                    'price_cents' => $option['price_cents'],
                    'is_taxable' => false,
                    'is_active' => true,
                    'is_family_provided' => true,
                ]);
            }
        }
    }

    /**
     * Whether the family provided urn is offered and carries a charge for the
     * processing, placement, and care of the cremated remains into it.
     */
    public function chargesForFamilyProvidedUrn(): bool
    {
        return $this->offers_family_provided_urn
            && $this->charges_for_family_provided_urn
            && $this->family_provided_urn_price_cents > 0;
    }

    /**
     * Whether families can add Away from Home Protection: only pre-need
     * stores offer it, and only once it has a price.
     */
    public function offersAwayFromHomeProtection(): bool
    {
        return $this->isPreNeed()
            && $this->offers_away_from_home_protection
            && $this->away_from_home_protection_price_cents > 0;
    }

    /**
     * Create or show the Away from Home Protection add-on when the store
     * offers it, at the store's price, and hide it when it doesn't. It's kept
     * rather than deleted so past orders still point at it.
     */
    public function syncAwayFromHomeProtectionProduct(): void
    {
        $product = $this->products()->where('is_away_from_home_protection', true)->first();

        if ($product) {
            $product->update([
                'is_active' => $this->offersAwayFromHomeProtection(),
                'price_cents' => $this->away_from_home_protection_price_cents,
            ]);

            return;
        }

        if (! $this->offersAwayFromHomeProtection()) {
            return;
        }

        $this->products()->create([
            'category' => ProductCategory::Addon,
            'name' => 'Away from Home Protection',
            'slug' => 'away-from-home-protection-'.str()->random(4),
            'description' => 'Covers the cost of bringing the person this arrangement is for back into our care should they pass away while away from home.',
            'price_cents' => $this->away_from_home_protection_price_cents,
            'is_taxable' => false,
            'is_active' => true,
            'is_away_from_home_protection' => true,
        ]);
    }

    /**
     * The host the storefront is served from, e.g. "riverside.example.com".
     */
    public function storefrontDomain(): string
    {
        return $this->slug.'.'.config('app.root_domain');
    }

    /**
     * The cities this store serves, for location-based package pricing.
     *
     * @return HasMany<StoreLocation, $this>
     */
    public function locations(): HasMany
    {
        return $this->hasMany(StoreLocation::class)->orderBy('state')->orderBy('city');
    }

    /**
     * Whether package prices depend on the city the family chooses. Only in
     * effect once at least one city has been added.
     */
    public function usesLocationPricing(): bool
    {
        return $this->location_pricing_enabled && $this->locations()->exists();
    }

    /**
     * Staff logins with access to this store. Each one's role here is on
     * ->membership->role.
     *
     * @return BelongsToMany<StoreUser, $this, StoreMembership, 'membership'>
     */
    public function staff(): BelongsToMany
    {
        return $this->belongsToMany(StoreUser::class, 'store_memberships')
            ->using(StoreMembership::class)
            ->as('membership')
            ->withPivot('id', 'role', 'receives_order_emails')
            ->withTimestamps();
    }

    /**
     * Staff (any role) who have signed in at least once, and have
     * not turned off order emails for this location.
     *
     * @return Collection<int, StoreUser>
     */
    public function staffReceivingOrderEmails(): Collection
    {
        return $this->staff()
            ->wherePivot('receives_order_emails', true)
            ->whereNotNull('invitation_accepted_at')
            ->get();
    }

    /**
     * Alert the store's staff who want order emails, plus its general email
     * (unless one of them already uses that address).
     */
    public function notifyStaff(Notification $notification): void
    {
        $staff = $this->staffReceivingOrderEmails();

        if ($staff->isNotEmpty()) {
            NotificationFacade::send($staff, $notification);
        }

        $generalEmailIsStaff = $staff->contains(fn (StoreUser $member) => strcasecmp($member->email, (string) $this->general_email) === 0);

        if ($this->general_email && ! $generalEmailIsStaff) {
            NotificationFacade::route('mail', $this->general_email)->notify($notification);
        }
    }

    /**
     * Owners of this store who have signed in at least once.
     *
     * @return Collection<int, StoreUser>
     */
    public function signedUpOwners(): Collection
    {
        return $this->staff()
            ->wherePivot('role', StoreUserRole::Owner->value)
            ->whereNotNull('invitation_accepted_at')
            ->get();
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function active(Builder $query): Builder
    {
        return $query->where('status', StoreStatus::Active);
    }

    /**
     * Public URL of the uploaded General Price List PDF, if the store has one.
     */
    public function generalPriceListUrl(): ?string
    {
        return $this->general_price_list_path
            ? Storage::disk('public')->url($this->general_price_list_path)
            : null;
    }

    /**
     * Whether families fill in Vital Statistics on a form on the funeral
     * home's own website instead of ours.
     */
    public function usesExternalVitalStatistics(): bool
    {
        return filled($this->vital_statistics_url);
    }

    /**
     * Public URL of the funeral home's uploaded logo, if the store has one.
     */
    public function brandLogoUrl(): ?string
    {
        return $this->brand_logo_path
            ? Storage::disk('public')->url($this->brand_logo_path)
            : null;
    }

    /**
     * The funeral home's brand color as "#rrggbb", or null when none (or an
     * unusable value) is set. It is written into a <style> tag, so anything
     * that is not a plain hex color is ignored.
     */
    public function brandColor(): ?string
    {
        $color = $this->brand_primary_color;

        return is_string($color) && preg_match(self::BRAND_COLOR_PATTERN, $color)
            ? strtolower($color)
            : null;
    }

    /**
     * White or near-black, whichever reads better on the brand color, so a
     * light brand color still gets legible button text.
     */
    public function brandForegroundColor(): string
    {
        $color = $this->brandColor();

        return $color === null ? '#ffffff' : BrandPalette::foregroundFor($color);
    }

    /**
     * The storefront's brand shades (50–950) generated from the brand color,
     * or null to keep the platform palette.
     *
     * @return array<int, string>|null
     */
    public function brandPalette(): ?array
    {
        $color = $this->brandColor();

        return $color === null ? null : BrandPalette::fromColor($color);
    }

    public function isPreNeed(): bool
    {
        return $this->sale_type === StoreSaleType::PreNeed;
    }

    public function isALaCarte(): bool
    {
        return $this->checkout_path === StorePath::ALaCarte;
    }

    /**
     * @return HasMany<StoreStripeAccount, $this>
     */
    public function stripeAccounts(): HasMany
    {
        return $this->hasMany(StoreStripeAccount::class);
    }

    /**
     * The store's Stripe account in the given mode, or a new unsaved one
     * when it hasn't connected one in that mode yet.
     */
    public function stripeAccountFor(StripeMode $mode): StoreStripeAccount
    {
        $account = $this->relationLoaded('stripeAccounts')
            ? $this->stripeAccounts->first(fn (StoreStripeAccount $account): bool => $account->mode === $mode)
            : $this->stripeAccounts()->where('mode', $mode)->first();

        return $account ?? new StoreStripeAccount(['store_id' => $this->id, 'mode' => $mode]);
    }

    /**
     * The Stripe account payments go to right now, for the store's mode.
     */
    public function stripeAccount(): StoreStripeAccount
    {
        return $this->stripeAccountFor($this->stripe_mode);
    }

    public function isStripeReady(): bool
    {
        return $this->stripeAccount()->isReady();
    }

    public function isTestMode(): bool
    {
        return $this->stripe_mode === StripeMode::Test;
    }

    /**
     * The platform's cut of an order, based on the store's own revenue (the
     * subtotal) only — never on sales tax or the processing fee. A flat fee
     * is capped at the subtotal so it can never exceed what the store earns.
     */
    public function platformFeeCentsFor(int $subtotalCents): int
    {
        return match ($this->platform_fee_model) {
            PlatformFeeModel::Percentage => (int) round($subtotalCents * $this->platform_fee_bps / 10000),
            PlatformFeeModel::FlatPerOrder => min($this->platform_fee_flat_cents, $subtotalCents),
            PlatformFeeModel::Subscription, PlatformFeeModel::None => 0,
        };
    }

    /**
     * Whether the store has a platform subscription Stripe is still billing
     * (including one that is past due), as opposed to none or a canceled one.
     */
    public function hasLiveSubscription(): bool
    {
        return $this->stripe_subscription_id !== null
            && in_array($this->subscription_status, ['active', 'trialing', 'past_due', 'unpaid'], true);
    }

    public function isSubscriptionPastDue(): bool
    {
        return in_array($this->subscription_status, ['past_due', 'unpaid'], true);
    }

    /**
     * On the subscription model but not (or no longer) being billed.
     */
    public function needsSubscriptionSetup(): bool
    {
        return $this->platform_fee_model === PlatformFeeModel::Subscription && ! $this->hasLiveSubscription();
    }

    public function taxRatePercent(): float
    {
        return $this->tax_rate_bps / 100;
    }

    /**
     * How this store orders one product category's cards, both in the admin
     * product list and on the storefront. Defaults to "custom" (the
     * Product::sort_order column) so a store with no preference set keeps
     * the behavior every category had before sort modes existed.
     */
    public function productSortMode(ProductCategory $category): ProductSortMode
    {
        $value = $this->settings['product_sort'][$category->value] ?? null;

        return $value ? (ProductSortMode::tryFrom($value) ?? ProductSortMode::Custom) : ProductSortMode::Custom;
    }

    /**
     * The store resolved for the current request by IdentifyStore, if any.
     */
    public static function current(): ?self
    {
        return app()->bound(self::class) ? app(self::class) : null;
    }
}
