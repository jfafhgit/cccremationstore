<?php

namespace App\Models;

use App\Enums\StripeMode;
use Database\Factories\StoreStripeAccountFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A store's Stripe Connect (Standard) account in one mode. An account made
 * with the test keys doesn't exist in live mode, and vice versa, so each
 * store has at most one of each.
 *
 * @property int $id
 * @property int $store_id
 * @property StripeMode $mode
 * @property string|null $stripe_account_id
 * @property bool $stripe_details_submitted
 * @property bool $stripe_charges_enabled
 * @property bool $stripe_payouts_enabled
 * @property string|null $stripe_payment_method_domain
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class StoreStripeAccount extends Model
{
    /** @use HasFactory<StoreStripeAccountFactory> */
    use HasFactory;

    protected $attributes = [
        'stripe_details_submitted' => false,
        'stripe_charges_enabled' => false,
        'stripe_payouts_enabled' => false,
    ];

    protected $fillable = [
        'store_id',
        'mode',
        'stripe_account_id',
        'stripe_details_submitted',
        'stripe_charges_enabled',
        'stripe_payouts_enabled',
        'stripe_payment_method_domain',
    ];

    protected function casts(): array
    {
        return [
            'mode' => StripeMode::class,
            'stripe_details_submitted' => 'boolean',
            'stripe_charges_enabled' => 'boolean',
            'stripe_payouts_enabled' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    /**
     * The other stores taking payments through this same Stripe account in
     * this mode, for locations of one business that share it.
     *
     * @return Collection<int, Store>
     */
    public function otherStoresSharing(): Collection
    {
        if (! $this->stripe_account_id) {
            return new Collection;
        }

        return Store::query()
            ->whereKeyNot($this->store_id)
            ->whereHas('stripeAccounts', fn (Builder $query) => $query
                ->where('mode', $this->mode)
                ->where('stripe_account_id', $this->stripe_account_id))
            ->orderBy('name')
            ->get();
    }

    /**
     * Connected and allowed by Stripe to take payments.
     */
    public function isReady(): bool
    {
        return $this->stripe_account_id !== null && $this->stripe_charges_enabled;
    }
}
