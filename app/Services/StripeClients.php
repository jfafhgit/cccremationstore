<?php

namespace App\Services;

use App\Enums\StripeMode;
use Stripe\StripeClient;

/**
 * The platform's Stripe clients and keys, one set per mode. Everything that
 * talks to Stripe gets its client here, for the mode of the store, order or
 * account it's working on.
 */
class StripeClients
{
    /** @var array<string, StripeClient> */
    private array $clients = [];

    /**
     * Built lazily, so injecting this never fails just because a mode's
     * secret key isn't configured; only actually talking to Stripe does.
     */
    public function for(StripeMode $mode): StripeClient
    {
        if (! isset($this->clients[$mode->value])) {
            $secret = config("services.stripe.{$mode->value}.secret");

            if (! is_string($secret) || $secret === '') {
                throw new \RuntimeException('The platform Stripe '.strtolower($mode->label()).' secret key (STRIPE_'.strtoupper($mode->value).'_SECRET_KEY) is not configured.');
            }

            $this->clients[$mode->value] = new StripeClient($secret);
        }

        return $this->clients[$mode->value];
    }

    public function publishableKey(StripeMode $mode): ?string
    {
        return config("services.stripe.{$mode->value}.key");
    }

    /**
     * The mode funeral homes' platform subscriptions are billed in.
     */
    public function billingMode(): StripeMode
    {
        return StripeMode::tryFrom((string) config('services.stripe.billing_mode')) ?? StripeMode::Live;
    }

    public function forBilling(): StripeClient
    {
        return $this->for($this->billingMode());
    }

    /**
     * Every configured webhook signing secret, across both modes.
     *
     * @return array<int, string>
     */
    public function webhookSecrets(): array
    {
        return array_values(array_filter(array_map(
            fn (string $key): mixed => config("services.stripe.{$key}"),
            ['test.webhook_secret', 'test.platform_webhook_secret', 'live.webhook_secret', 'live.platform_webhook_secret'],
        ), fn (mixed $secret): bool => is_string($secret) && $secret !== ''));
    }
}
