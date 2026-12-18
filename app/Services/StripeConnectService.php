<?php

namespace App\Services;

use App\Enums\StripeMode;
use App\Models\Store;
use App\Models\StoreStripeAccount;
use Illuminate\Support\Facades\Log;
use Stripe\Account;
use Stripe\AccountLink;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;

/**
 * Handles onboarding each funeral home's own Stripe Connect (Standard)
 * account, one per mode: a test account to try the storefront with, and a
 * live one for real payments. Money for that store's orders is charged
 * directly onto the account for the store's current mode (a "direct
 * charge"), with an application fee sent to the platform account — see
 * CheckoutService.
 */
class StripeConnectService
{
    public function __construct(private readonly StripeClients $stripe) {}

    /**
     * Ensure the store has a Stripe Connect account in this mode, creating
     * one if needed. The email pre-fills Stripe's form; it defaults to the
     * store's contact email, but an owner onboarding themselves passes their own.
     */
    public function ensureAccount(Store $store, StripeMode $mode, ?string $email = null): StoreStripeAccount
    {
        $account = $store->stripeAccountFor($mode);

        if ($account->stripe_account_id) {
            return $account;
        }

        $stripeAccount = $this->stripe->for($mode)->accounts->create([
            'type' => 'standard',
            'email' => $email ?? $store->contact_email,
            'business_type' => 'company',
            'company' => array_filter([
                'name' => $store->name,
            ]),
            'metadata' => [
                'store_id' => (string) $store->id,
                'store_slug' => $store->slug,
            ],
        ]);

        $account->forceFill(['stripe_account_id' => $stripeAccount->id])->save();
        $store->unsetRelation('stripeAccounts');

        return $account;
    }

    public function createOnboardingLink(Store $store, StripeMode $mode, string $returnUrl, string $refreshUrl, ?string $email = null): AccountLink
    {
        $account = $this->ensureAccount($store, $mode, $email);

        return $this->stripe->for($mode)->accountLinks->create([
            'account' => $account->stripe_account_id,
            'return_url' => $returnUrl,
            'refresh_url' => $refreshUrl,
            'type' => 'account_onboarding',
        ]);
    }

    public function retrieveAccount(StoreStripeAccount $account): ?Account
    {
        if (! $account->stripe_account_id) {
            return null;
        }

        return $this->stripe->for($account->mode)->accounts->retrieve($account->stripe_account_id);
    }

    /**
     * Unlink a connected account whose onboarding was never finished — e.g.
     * one created with the wrong email, which Stripe then won't let the
     * merchant change — so the next "Connect Stripe" starts over with a new
     * account using the store's current contact email. Re-checks with Stripe
     * first and refuses once details have been submitted, since that account
     * may already be the merchant's real one.
     */
    public function resetUnfinishedAccount(Store $store, StripeMode $mode): StoreStripeAccount
    {
        $account = $store->stripeAccountFor($mode);

        try {
            $account = $this->syncAccountStatus($account);
        } catch (InvalidRequestException $e) {
            // Already deleted from the Stripe dashboard — nothing to protect.
            if ($e->getStripeCode() !== 'resource_missing') {
                throw $e;
            }
        }

        if ($account->stripe_details_submitted) {
            throw new \RuntimeException('This Stripe account has already been onboarded and cannot be reset.');
        }

        if ($account->exists) {
            $account->forceFill([
                'stripe_account_id' => null,
                'stripe_details_submitted' => false,
                'stripe_charges_enabled' => false,
                'stripe_payouts_enabled' => false,
                // Registered with the old account, so the new one must register it again.
                'stripe_payment_method_domain' => null,
            ])->save();
        }

        $store->unsetRelation('stripeAccounts');

        return $account;
    }

    /**
     * Take payments for this store through another store's Stripe account in
     * this mode, for locations of one business that share a bank account, so
     * they onboard with Stripe once. Payouts for all of them land together;
     * each order still records its store. Only between stores of the same
     * type, since pre-need money must stay apart from at-need money.
     */
    public function linkSharedAccount(Store $store, StripeMode $mode, Store $source): StoreStripeAccount
    {
        $sourceAccount = $source->stripeAccountFor($mode);
        $account = $store->stripeAccountFor($mode);

        if ($source->is($store) || ! $sourceAccount->isReady()) {
            throw new \RuntimeException('Pick another store whose Stripe account can already take payments.');
        }

        if ($source->sale_type !== $store->sale_type) {
            throw new \RuntimeException('Pre-need and at-need stores cannot share a Stripe account.');
        }

        if ($account->stripe_account_id) {
            throw new \RuntimeException('This store already has its own Stripe account in this mode.');
        }

        $account->forceFill([
            'stripe_account_id' => $sourceAccount->stripe_account_id,
            'stripe_details_submitted' => $sourceAccount->stripe_details_submitted,
            'stripe_charges_enabled' => $sourceAccount->stripe_charges_enabled,
            'stripe_payouts_enabled' => $sourceAccount->stripe_payouts_enabled,
            // This store's own domain still needs registering with the account.
            'stripe_payment_method_domain' => null,
        ])->save();

        $store->unsetRelation('stripeAccounts');

        return $this->ensurePaymentMethodDomain($account);
    }

    /**
     * Stop taking this store's payments through the Stripe account it shares
     * with other stores. The account itself carries on for them. A live store
     * keeps its live account until it's switched back to test mode.
     */
    public function unlinkSharedAccount(Store $store, StripeMode $mode): StoreStripeAccount
    {
        $account = $store->stripeAccountFor($mode);

        if ($account->otherStoresSharing()->isEmpty()) {
            throw new \RuntimeException('This store\'s Stripe account is not shared with another store.');
        }

        if ($mode === StripeMode::Live && $store->stripe_mode === StripeMode::Live) {
            throw new \RuntimeException('Switch the store back to test mode before it stops sharing its live Stripe account.');
        }

        return $this->clearAccount($store, $account);
    }

    /**
     * Unlink the store's Stripe account in this mode, even one that finished
     * onboarding, so the next "Connect Stripe" starts a new one; e.g. after
     * the platform moves to another Stripe account, which can't reach the
     * accounts connected to the old one. Only forgets the link here, without
     * asking Stripe, since Stripe may no longer let this platform reach it.
     * A live store keeps its live account until it's switched back to test.
     */
    public function disconnectAccount(Store $store, StripeMode $mode): StoreStripeAccount
    {
        $account = $store->stripeAccountFor($mode);

        if (! $account->stripe_account_id) {
            throw new \RuntimeException('This store has no Stripe account connected in this mode.');
        }

        if ($mode === StripeMode::Live && $store->stripe_mode === StripeMode::Live) {
            throw new \RuntimeException('Switch the store back to test mode before disconnecting its live Stripe account.');
        }

        return $this->clearAccount($store, $account);
    }

    private function clearAccount(Store $store, StoreStripeAccount $account): StoreStripeAccount
    {
        $account->forceFill([
            'stripe_account_id' => null,
            'stripe_details_submitted' => false,
            'stripe_charges_enabled' => false,
            'stripe_payouts_enabled' => false,
            'stripe_payment_method_domain' => null,
        ])->save();

        $store->unsetRelation('stripeAccounts');

        return $account;
    }

    /**
     * Refresh the account's cached status. Call this after the merchant
     * returns from onboarding, and from the account.updated webhook.
     */
    public function syncAccountStatus(StoreStripeAccount $account): StoreStripeAccount
    {
        $stripeAccount = $this->retrieveAccount($account);

        if (! $stripeAccount) {
            return $account;
        }

        $account->forceFill([
            'stripe_details_submitted' => (bool) $stripeAccount->details_submitted,
            'stripe_charges_enabled' => (bool) $stripeAccount->charges_enabled,
            'stripe_payouts_enabled' => (bool) $stripeAccount->payouts_enabled,
        ])->save();

        return $this->ensurePaymentMethodDomain($account);
    }

    /**
     * Move the store's payments to the other mode. Going live needs a live
     * account Stripe allows to take payments, so a live store always has one.
     */
    public function switchMode(Store $store, StripeMode $mode): Store
    {
        if ($mode === StripeMode::Live && ! $store->stripeAccountFor(StripeMode::Live)->isReady()) {
            throw new \RuntimeException('Connect a live Stripe account that can take payments before going live.');
        }

        $store->forceFill(['stripe_mode' => $mode])->save();

        return $store;
    }

    /**
     * Register the storefront's domain with the store's Stripe account,
     * which Stripe requires (per domain, per account, for direct charges)
     * before Apple Pay and Google Pay can appear in the Payment Element.
     * Remembered on the account, so it runs once per domain — and again after
     * a subdomain change. A failure is logged rather than thrown: card
     * payments still work without it, just without the wallets.
     */
    public function ensurePaymentMethodDomain(StoreStripeAccount $account): StoreStripeAccount
    {
        $domain = $account->store->storefrontDomain();

        if (! $account->isReady() || $account->stripe_payment_method_domain === $domain) {
            return $account;
        }

        $options = ['stripe_account' => $account->stripe_account_id];

        try {
            $client = $this->stripe->for($account->mode);
            $existing = $client->paymentMethodDomains->all(['domain_name' => $domain, 'limit' => 1], $options)->data[0] ?? null;

            if (! $existing) {
                $client->paymentMethodDomains->create(['domain_name' => $domain], $options);
            } elseif (! $existing->enabled) {
                $client->paymentMethodDomains->update($existing->id, ['enabled' => true], $options);
            }
        } catch (ApiErrorException|\RuntimeException $e) {
            Log::warning('Could not register the storefront domain for Apple Pay / Google Pay.', [
                'store_id' => $account->store_id,
                'mode' => $account->mode->value,
                'domain' => $domain,
                'error' => $e->getMessage(),
            ]);

            return $account;
        }

        $account->forceFill(['stripe_payment_method_domain' => $domain])->save();

        return $account;
    }
}
