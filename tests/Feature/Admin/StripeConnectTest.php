<?php

use App\Enums\StripeMode;
use App\Models\Store;
use App\Models\StoreStripeAccount;
use App\Models\User;
use App\Services\StripeConnectService;
use Livewire\Livewire;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

beforeEach(function () {
    config([
        'services.stripe.test.secret' => 'sk_test_fake',
        'services.stripe.live.secret' => 'sk_live_fake',
    ]);

    $this->actingAs(User::factory()->create());

    // What Stripe reports for the connected account; null means it no
    // longer exists (e.g. deleted from the Stripe dashboard).
    $this->stripeAccount = new class implements ClientInterface
    {
        public ?array $account = [
            'id' => 'acct_test123',
            'object' => 'account',
            'details_submitted' => true,
            'charges_enabled' => true,
            'payouts_enabled' => false,
        ];

        /** @var array<int, string> the secret key each request was made with */
        public array $keysUsed = [];

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            foreach ($headers as $header) {
                if (str_starts_with($header, 'Authorization: Bearer ')) {
                    $this->keysUsed[] = substr($header, strlen('Authorization: Bearer '));
                }
            }

            if ($this->account === null) {
                return [json_encode(['error' => [
                    'type' => 'invalid_request_error',
                    'code' => 'resource_missing',
                    'message' => 'No such account',
                ]]), 404, []];
            }

            return [json_encode($this->account), 200, []];
        }
    };

    ApiRequestor::setHttpClient($this->stripeAccount);
});

afterEach(function () {
    ApiRequestor::setHttpClient(null);
});

test('creating a connected account saves it as the store\'s account for that mode, using that mode\'s keys', function (StripeMode $mode, string $expectedKey) {
    $store = Store::factory()->create();

    app(StripeConnectService::class)->ensureAccount($store, $mode);

    expect($store->stripeAccountFor($mode)->stripe_account_id)->toBe('acct_test123')
        ->and($this->stripeAccount->keysUsed)->toBe([$expectedKey]);
})->with([
    'test' => [StripeMode::Test, 'sk_test_fake'],
    'live' => [StripeMode::Live, 'sk_live_fake'],
]);

test('syncing account status saves the capability flags on the account', function () {
    $account = StoreStripeAccount::factory()->create([
        'stripe_charges_enabled' => false,
        'stripe_payouts_enabled' => true,
    ]);

    app(StripeConnectService::class)->syncAccountStatus($account);

    $account->refresh();
    expect($account->stripe_charges_enabled)->toBeTrue()
        ->and($account->stripe_payouts_enabled)->toBeFalse()
        ->and($account->store->isStripeReady())->toBeTrue();
});

test('an admin can start over when stripe onboarding was never finished', function () {
    $this->stripeAccount->account = [...$this->stripeAccount->account, 'details_submitted' => false, 'charges_enabled' => false];
    $account = StoreStripeAccount::factory()->unfinished()->create(['stripe_account_id' => 'acct_test123']);

    Livewire::test('pages::admin.stores.show', ['store' => $account->store_id])
        ->assertSee('Start over')
        ->call('resetStripeConnection', 'test')
        ->assertDontSee('Start over');

    expect($account->fresh()->stripe_account_id)->toBeNull();
});

test('starting over works when the account was already deleted in stripe', function () {
    $this->stripeAccount->account = null;
    $account = StoreStripeAccount::factory()->unfinished()->create(['stripe_account_id' => 'acct_test123']);

    app(StripeConnectService::class)->resetUnfinishedAccount($account->store, StripeMode::Test);

    expect($account->fresh()->stripe_account_id)->toBeNull();
});

test('starting over forgets the wallet domain registered with the old account', function () {
    $this->stripeAccount->account = null;
    $account = StoreStripeAccount::factory()->unfinished()->create([
        'stripe_account_id' => 'acct_test123',
        'stripe_payment_method_domain' => 'riverside.example.com',
    ]);

    app(StripeConnectService::class)->resetUnfinishedAccount($account->store, StripeMode::Test);

    expect($account->fresh()->stripe_payment_method_domain)->toBeNull();
});

test('an onboarded stripe account cannot be reset even if the store has not synced yet', function () {
    // Stripe says onboarding is done, but the account's cached flags are stale.
    $account = StoreStripeAccount::factory()->unfinished()->create(['stripe_account_id' => 'acct_test123']);

    Livewire::test('pages::admin.stores.show', ['store' => $account->store_id])
        ->call('resetStripeConnection', 'test');

    $account->refresh();
    expect($account->stripe_account_id)->toBe('acct_test123')
        ->and($account->stripe_details_submitted)->toBeTrue();
});

test('a new store starts in test mode', function () {
    expect(Store::factory()->create()->stripe_mode)->toBe(StripeMode::Test);
});

test('a store cannot go live until its live account can take payments', function () {
    $store = Store::factory()->stripeConnected()->create();
    StoreStripeAccount::factory()->live()->unfinished()->for($store)->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->assertDontSeeHtml("switchStripeMode('live')")
        ->call('switchStripeMode', 'live');

    expect($store->fresh()->stripe_mode)->toBe(StripeMode::Test);
});

test('a store with a ready live account can go live and switch back to test', function () {
    $store = Store::factory()->stripeConnected()->create();
    $liveAccount = StoreStripeAccount::factory()->live()->for($store)->create();

    $component = Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->assertSeeHtml("switchStripeMode('live')")
        ->call('switchStripeMode', 'live');

    expect($store->fresh()->stripe_mode)->toBe(StripeMode::Live)
        ->and($store->fresh()->stripeAccount()->is($liveAccount))->toBeTrue();

    $component->call('switchStripeMode', 'test');

    expect($store->fresh()->stripe_mode)->toBe(StripeMode::Test);
});
