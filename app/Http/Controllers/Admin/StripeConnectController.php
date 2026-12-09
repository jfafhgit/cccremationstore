<?php

namespace App\Http\Controllers\Admin;

use App\Enums\StripeMode;
use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\StripeConnectService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;

/**
 * Onboards a store's Stripe account in either mode from admin, for stores
 * whose Stripe account the platform manages (and for the test account,
 * which the funeral home never sees).
 */
class StripeConnectController extends Controller
{
    public function __construct(private readonly StripeConnectService $stripeConnect) {}

    public function connect(Store $store, StripeMode $mode): RedirectResponse
    {
        try {
            $link = $this->stripeConnect->createOnboardingLink(
                $store,
                $mode,
                returnUrl: route('admin.stores.stripe.return', [$store, $mode]),
                refreshUrl: route('admin.stores.stripe.refresh', [$store, $mode]),
            );
        } catch (ApiErrorException|\RuntimeException $e) {
            Log::error('Admin Stripe onboarding failed.', [
                'store_id' => $store->id,
                'mode' => $mode->value,
                'message' => $e->getMessage(),
            ]);

            return redirect()->route('admin.stores.show', $store)
                ->with('error', __('Could not start :mode Stripe onboarding: :message', ['mode' => strtolower($mode->label()), 'message' => $e->getMessage()]));
        }

        return redirect()->away($link->url);
    }

    public function refresh(Store $store, StripeMode $mode): RedirectResponse
    {
        return $this->connect($store, $mode);
    }

    public function return(Store $store, StripeMode $mode): RedirectResponse
    {
        $this->stripeConnect->syncAccountStatus($store->stripeAccountFor($mode));

        return redirect()->route('admin.stores.show', $store)
            ->with('status', 'Stripe account status updated.');
    }
}
