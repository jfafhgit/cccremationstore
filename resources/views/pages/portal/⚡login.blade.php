<?php

use App\Http\Controllers\Portal\StaffSingleSignOnController;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts::portal')] class extends Component
{
    /**
     * Why a WorkOS sign-in sent the person back here, if it did.
     */
    public ?string $singleSignOnError = null;

    /**
     * WorkOS turned up an account without access here, so offer to sign in
     * with a different one.
     */
    public bool $offerDifferentAccount = false;

    public function mount(): void
    {
        $reason = request()->query('sso');
        $accountToken = request()->query('account');
        $turnedAwayEmail = $reason === 'no-access' && is_string($accountToken)
            ? StaffSingleSignOnController::pullTurnedAwayEmail($accountToken)
            : null;

        $this->offerDifferentAccount = $reason === 'no-access';

        $this->singleSignOnError = match (true) {
            $turnedAwayEmail !== null => __('You\'re signed in to Treasured Memories as :email, which does not have access to this location. Use a different account, or ask your funeral home\'s owner or a Treasured Memories admin to add you.', ['email' => $turnedAwayEmail]),
            $reason === 'no-access' => __('That account does not have access to this location. Use a different account, or ask your funeral home\'s owner or a Treasured Memories admin to add you.'),
            $reason === 'failed' => __('Single sign-on did not complete. Please try again.'),
            default => null,
        };
    }
}; ?>

<div class="w-full max-w-sm rounded-2xl border border-brand-100 bg-white p-8 shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
    <x-portal-store-mark :store="\App\Models\Store::current()" class="mb-6" />
    <flux:heading size="xl" class="font-serif">{{ __('Staff sign in') }}</flux:heading>
    <flux:subheading class="mt-1">{{ __(':store staff portal', ['store' => \App\Models\Store::current()?->name]) }}</flux:subheading>

    @if ($singleSignOnError)
        <flux:callout variant="danger" icon="exclamation-triangle" class="mt-6" :text="$singleSignOnError" />
    @endif

    {{-- Full page loads, not wire:navigate: WorkOS is on another domain. --}}
    @if ($offerDifferentAccount)
        <flux:button :href="route('staff-sso.redirect', ['store' => \App\Models\Store::current()->slug, 'switch_account' => 1])" variant="primary" class="mt-6 w-full !bg-brand-700 hover:!bg-brand-800">
            {{ __('Use a different account') }}
        </flux:button>
    @else
        <flux:button :href="route('staff-sso.redirect', ['store' => \App\Models\Store::current()->slug])" variant="primary" class="mt-6 w-full !bg-brand-700 hover:!bg-brand-800">
            {{ __('Sign in with Treasured Memories') }}
        </flux:button>

        <flux:text class="mt-4 text-center text-sm">
            {{ __('Use the email address your funeral home added you with. First time here? You can create your Treasured Memories login on the next screen.') }}
        </flux:text>
    @endif
</div>
