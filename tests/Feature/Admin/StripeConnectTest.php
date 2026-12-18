<?php

use App\Enums\StoreSaleType;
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

test('an admin can disconnect an onboarded stripe account without reaching stripe', function () {
    // The account belongs to another platform now, so Stripe would refuse.
    $this->stripeAccount->account = null;
    $account = StoreStripeAccount::factory()->create([
        'stripe_account_id' => 'acct_test123',
        'stripe_payment_method_domain' => 'riverside.example.com',
    ]);

    Livewire::test('pages::admin.stores.show', ['store' => $account->store_id])
        ->assertSee('Disconnect Stripe')
        ->call('disconnectStripeAccount', 'test')
        ->assertDontSee('Disconnect Stripe');

    $account->refresh();
    expect($account->stripe_account_id)->toBeNull()
        ->and($account->stripe_charges_enabled)->toBeFalse()
        ->and($account->stripe_payment_method_domain)->toBeNull()
        ->and($this->stripeAccount->keysUsed)->toBe([]);
});

test('a live store cannot disconnect its live stripe account until it switches back to test', function () {
    $store = Store::factory()->stripeConnected(StripeMode::Live)->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->assertDontSeeHtml("disconnectStripeAccount('live')")
        ->call('disconnectStripeAccount', 'live');

    expect($store->fresh()->stripeAccountFor(StripeMode::Live)->isReady())->toBeTrue();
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

test('an admin can share another store\'s ready stripe account', function () {
    $source = Store::factory()->stripeConnected(StripeMode::Live)->create(['name' => 'Riverside']);
    $sourceAccount = $source->stripeAccountFor(StripeMode::Live);
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->set('shareStripeFrom.live', (string) $source->id)
        ->call('shareStripeAccount', 'live')
        ->assertHasNoErrors()
        ->assertSee('Shared with: Riverside');

    $account = $store->fresh()->stripeAccountFor(StripeMode::Live);
    expect($account->stripe_account_id)->toBe($sourceAccount->stripe_account_id)
        ->and($account->isReady())->toBeTrue()
        ->and($sourceAccount->fresh()->otherStoresSharing()->pluck('id')->all())->toBe([$store->id]);
});

test('a stripe account cannot be shared when it is not allowed', function (Closure $makeSource, Closure $prepareStore) {
    $source = $makeSource();
    $store = Store::factory()->create();
    $prepareStore($store);
    $accountBefore = $store->stripeAccountFor(StripeMode::Test)->stripe_account_id;

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->set('shareStripeFrom.test', (string) $source->id)
        ->call('shareStripeAccount', 'test')
        ->assertHasErrors('shareStripeFrom.test');

    expect($store->fresh()->stripeAccountFor(StripeMode::Test)->stripe_account_id)->toBe($accountBefore);
})->with([
    'pre-need with at-need' => [
        fn () => Store::factory()->stripeConnected()->create(['sale_type' => StoreSaleType::PreNeed]),
        fn (Store $store) => null,
    ],
    'an account still onboarding' => [
        fn () => StoreStripeAccount::factory()->unfinished()->create()->store,
        fn (Store $store) => null,
    ],
    'a store that already has its own account' => [
        fn () => Store::factory()->stripeConnected()->create(),
        fn (Store $store) => StoreStripeAccount::factory()->unfinished()->for($store)->create(),
    ],
]);

test('stopping sharing unlinks only this store', function () {
    $source = Store::factory()->stripeConnected()->create();
    $store = Store::factory()->create();
    app(StripeConnectService::class)->linkSharedAccount($store, StripeMode::Test, $source);

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->call('stopSharingStripeAccount', 'test');

    expect($store->fresh()->stripeAccountFor(StripeMode::Test)->stripe_account_id)->toBeNull()
        ->and($source->fresh()->stripeAccountFor(StripeMode::Test)->isReady())->toBeTrue();
});

test('a live store keeps sharing its live stripe account until it switches back to test', function () {
    $source = Store::factory()->stripeConnected(StripeMode::Live)->create();
    $store = Store::factory()->create(['stripe_mode' => StripeMode::Live]);
    app(StripeConnectService::class)->linkSharedAccount($store, StripeMode::Live, $source);

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->call('stopSharingStripeAccount', 'live');

    expect($store->fresh()->stripeAccountFor(StripeMode::Live)->isReady())->toBeTrue();
});

test('a store sharing a stripe account cannot change its store type', function () {
    $source = Store::factory()->stripeConnected()->create();
    $store = Store::factory()->create();
    app(StripeConnectService::class)->linkSharedAccount($store, StripeMode::Test, $source);

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->set('saleType', StoreSaleType::PreNeed->value)
        ->call('save')
        ->assertHasErrors('saleType');

    expect($store->fresh()->sale_type)->toBe(StoreSaleType::AtNeed);
});

test('an account.updated webhook syncs every store sharing the account', function () {
    $this->stripeAccount->account = [...$this->stripeAccount->account, 'charges_enabled' => false];
    $accounts = StoreStripeAccount::factory()->count(2)->create(['stripe_account_id' => 'acct_test123']);

    $this->postJson(route('stripe.webhook'), stripeEvent('account.updated', 'acct_test123', $this->stripeAccount->account))
        ->assertOk();

    expect($accounts->map(fn (StoreStripeAccount $account): bool => $account->fresh()->stripe_charges_enabled)->all())
        ->toBe([false, false]);
});
