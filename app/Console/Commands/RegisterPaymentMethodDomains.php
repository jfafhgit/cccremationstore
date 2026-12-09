<?php

namespace App\Console\Commands;

use App\Models\StoreStripeAccount;
use App\Services\StripeConnectService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('stripe:register-payment-domains')]
#[Description('Register each Stripe-connected storefront domain for Apple Pay and Google Pay')]
class RegisterPaymentMethodDomains extends Command
{
    /**
     * Accounts are registered automatically when they finish connecting
     * Stripe; this covers accounts connected before that, and retries any
     * whose registration failed. Each store's test and live accounts are
     * registered separately, as Stripe requires.
     */
    public function handle(StripeConnectService $stripeConnect): int
    {
        $accounts = StoreStripeAccount::with('store')
            ->whereNotNull('stripe_account_id')
            ->where('stripe_charges_enabled', true)
            ->whereHas('store')
            ->get();

        foreach ($accounts as $account) {
            $account = $stripeConnect->ensurePaymentMethodDomain($account);
            $domain = $account->store->storefrontDomain();
            $mode = strtolower($account->mode->label());

            $account->stripe_payment_method_domain === $domain
                ? $this->components->info("Registered {$domain} ({$mode})")
                : $this->components->error("Could not register {$domain} ({$mode}, see the log)");
        }

        return self::SUCCESS;
    }
}
