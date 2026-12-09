{{-- Shown across the storefront while the store's payments are in test mode. --}}
@if ($store?->isTestMode())
    <div class="bg-amber-100 px-4 py-2 text-center text-sm text-amber-900" role="status">
        <span class="font-semibold">{{ __('Test mode') }}</span>
        &middot; {{ __('No real charges are made. Pay with a Stripe test card, such as 4242 4242 4242 4242.') }}
    </div>
@endif
