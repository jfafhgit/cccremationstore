<?php

namespace App\Http\Controllers;

use App\Enums\StripeMode;
use App\Models\Order;
use App\Models\Store;
use App\Models\StoreStripeAccount;
use App\Services\CheckoutService;
use App\Services\PlatformBillingService;
use App\Services\RefundService;
use App\Services\StripeClients;
use App\Services\StripeConnectService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Stripe\Account;
use Stripe\Charge;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\PaymentIntent;
use Stripe\Refund;
use Stripe\Subscription;
use Stripe\Webhook;

/**
 * Receives Stripe webhooks at a single URL (route('stripe.webhook')). In the
 * Stripe Dashboard, in both test mode (or the Sandbox) and live mode, point
 * two endpoints here:
 *  - "Connected accounts" (STRIPE_{TEST,LIVE}_WEBHOOK_SECRET):
 *    payment_intent.succeeded, payment_intent.payment_failed,
 *    charge.refunded, charge.refund.updated, account.updated.
 *  - "Your account" (STRIPE_{TEST,LIVE}_PLATFORM_WEBHOOK_SECRET):
 *    checkout.session.completed, customer.subscription.created,
 *    customer.subscription.updated, customer.subscription.deleted.
 * Each event says whether it's live, which decides the mode it's handled in.
 */
class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, StripeClients $stripe, CheckoutService $checkout, StripeConnectService $stripeConnect, PlatformBillingService $billing, RefundService $refunds): Response
    {
        $secrets = $stripe->webhookSecrets();

        if (! $secrets && ! app()->environment('local', 'testing')) {
            Log::error('Rejected a Stripe webhook: no STRIPE_TEST_WEBHOOK_SECRET or STRIPE_LIVE_WEBHOOK_SECRET is configured.');

            return response('Webhook secret not configured', 500);
        }

        $event = $this->constructEvent($request, $secrets);

        if (! $event) {
            return response('Invalid signature', 400);
        }

        $mode = StripeMode::fromLivemode((bool) ($event['livemode'] ?? false));
        $isBillingMode = $mode === $stripe->billingMode();

        match ($event->type) {
            'payment_intent.succeeded',
            'payment_intent.payment_failed' => $this->handlePaymentIntentEvent($event, $mode, $checkout),
            'charge.refunded',
            'charge.refund.updated' => $this->handleRefundEvent($event, $mode, $refunds),
            'account.updated' => $this->handleAccountUpdated($event, $mode, $stripeConnect),
            // Platform billing happens in one mode only; the other mode's
            // subscriptions (e.g. tried out in test mode) aren't the store's.
            'checkout.session.completed' => $isBillingMode ? $this->handleCheckoutCompleted($event, $billing) : null,
            'customer.subscription.created',
            'customer.subscription.updated',
            'customer.subscription.deleted' => $isBillingMode ? $this->handleSubscriptionEvent($event, $billing) : null,
            default => null,
        };

        return response('ok');
    }

    /**
     * Verify the payload against whichever endpoint's secret signed it.
     *
     * @param  array<int, string>  $secrets
     */
    private function constructEvent(Request $request, array $secrets): ?Event
    {
        try {
            if (! $secrets) {
                return Event::constructFrom(json_decode($request->getContent(), true));
            }

            foreach ($secrets as $secret) {
                try {
                    return Webhook::constructEvent($request->getContent(), $request->header('Stripe-Signature', ''), $secret);
                } catch (SignatureVerificationException) {
                    continue;
                }
            }
        } catch (\UnexpectedValueException $e) {
            Log::warning('Stripe webhook payload could not be parsed.', ['message' => $e->getMessage()]);

            return null;
        }

        Log::warning('Stripe webhook signature verification failed.');

        return null;
    }

    private function handleCheckoutCompleted(Event $event, PlatformBillingService $billing): void
    {
        /** @var CheckoutSession $session */
        $session = $event->data->object;

        // Only the platform's own subscription checkouts — never a connected
        // account's own Checkout sessions.
        if ($event->account !== null || $session->mode !== 'subscription') {
            return;
        }

        if ($store = Store::whereKey($session->metadata['store_id'] ?? null)->first()) {
            $billing->completeCheckout($store, $session->id);
        }
    }

    private function handleSubscriptionEvent(Event $event, PlatformBillingService $billing): void
    {
        /** @var Subscription $subscription */
        $subscription = $event->data->object;

        // A connected account's own subscriptions are none of our business.
        if ($event->account !== null) {
            return;
        }

        $store = Store::where('stripe_subscription_id', $subscription->id)->first();

        // The subscription can be reported before the checkout completion
        // that links it to the store has been processed.
        if (! $store && ($storeId = $subscription->metadata['store_id'] ?? null)) {
            $store = Store::whereKey($storeId)->whereNull('stripe_subscription_id')->first();
            $store?->forceFill(['stripe_subscription_id' => $subscription->id])->save();
        }

        if ($store) {
            $billing->syncSubscription($store);
        }
    }

    private function handlePaymentIntentEvent(Event $event, StripeMode $mode, CheckoutService $checkout): void
    {
        /** @var PaymentIntent $intent */
        $intent = $event->data->object;

        $order = $this->orderFor($event, $mode, $intent->id);

        if (! $order) {
            return;
        }

        if ($event->type === 'payment_intent.payment_failed') {
            // The order simply stays pending; the family can retry from
            // the checkout or the return page.
            Log::info('Stripe payment attempt failed.', [
                'order_id' => $order->id,
                'reason' => $intent->last_payment_error->message ?? null,
            ]);

            return;
        }

        $checkout->syncPaymentStatus($order);
    }

    /**
     * A refund was issued (from our admin or the store's Stripe dashboard) or
     * changed status. Re-reads the refunds from Stripe rather than trusting
     * the payload.
     */
    private function handleRefundEvent(Event $event, StripeMode $mode, RefundService $refunds): void
    {
        /** @var Charge|Refund $object */
        $object = $event->data->object;

        if (! is_string($object->payment_intent)) {
            return;
        }

        if ($order = $this->orderFor($event, $mode, $object->payment_intent)) {
            $refunds->syncFromStripe($order);
        }
    }

    /**
     * Only act on an event if it came from the same mode and connected
     * account the order was charged on.
     */
    private function orderFor(Event $event, StripeMode $mode, string $paymentIntentId): ?Order
    {
        $order = Order::where('stripe_payment_intent_id', $paymentIntentId)->first();

        if ($order && ($event->account !== $order->stripe_account_id || $mode !== $order->stripe_mode)) {
            Log::warning('Ignored a Stripe webhook whose connected account or mode does not match the order.', [
                'order_id' => $order->id,
                'event_account' => $event->account,
                'event_mode' => $mode->value,
            ]);

            return null;
        }

        return $order;
    }

    private function handleAccountUpdated(Event $event, StripeMode $mode, StripeConnectService $stripeConnect): void
    {
        /** @var Account $account */
        $account = $event->data->object;

        // Several stores can share one account, so each of them is synced.
        StoreStripeAccount::where('stripe_account_id', $account->id)
            ->where('mode', $mode)
            ->get()
            ->each(fn (StoreStripeAccount $storeAccount) => $stripeConnect->syncAccountStatus($storeAccount));
    }
}
