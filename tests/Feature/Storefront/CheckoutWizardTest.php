<?php

use App\Enums\OrderTiming;
use App\Enums\ProductCategory;
use App\Enums\StorePath;
use App\Enums\StoreSaleType;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Services\Cart;
use App\Services\CheckoutService;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->store = Store::factory()->stripeConnected()->create();
    actingAsTenant($this->store);

    $this->package = Product::factory()->for($this->store)->category(ProductCategory::Package)->create([
        'price_cents' => 100000,
    ]);

    $this->keepsake = Product::factory()->for($this->store)->category(ProductCategory::Keepsake)->create([
        'price_cents' => 5000,
    ]);
});

function fillMinimalDetails($component): void
{
    $component
        ->set('deceasedFirstName', 'Pat')
        ->set('deceasedLastName', 'Rivera')
        ->set('relationshipToDeceased', 'Adult child')
        ->set('purchaserFirstName', 'Sam')
        ->set('purchaserLastName', 'Rivera')
        ->set('purchaserEmail', 'sam@example.com')
        ->set('purchaserPhone', '555-0100');
}

function preNeedDetailsStep(Product $package): Testable
{
    return Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $package->id)
        ->call('goToContainers')
        ->call('goToAddons')
        ->call('goToKeepsakes')
        ->call('goToDetails');
}

test('the wizard walks through every step in order', function () {
    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page']);

    expect($component->get('step'))->toBe('timing');

    $component->call('selectPackage', $this->package->id);

    // The timing step's "Continue" must land on containers, not skip
    // straight to details — this was a real bug caught during manual
    // verification (the button called goToDetails() directly).
    $component->call('goToContainers');
    expect($component->get('step'))->toBe('containers');

    $component->call('goToAddons');
    expect($component->get('step'))->toBe('addons');

    $component->call('goToKeepsakes');
    expect($component->get('step'))->toBe('keepsakes');

    $component->call('goToDetails');
    expect($component->get('step'))->toBe('details');
});

test('a package must be selected before continuing past the container step', function () {
    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page']);

    $component->call('goToContainers');
    $component->call('goToAddons');

    $component->assertHasErrors('package');
    expect($component->get('step'))->toBe('containers');
});

test('submitting details creates an order with the cart contents', function () {
    config(['services.stripe.test.secret' => null]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page']);
    $component->call('selectPackage', $this->package->id);
    $component->call('goToContainers');
    $component->call('goToAddons');
    $component->call('goToKeepsakes');
    $component->call('setKeepsakeQty', $this->keepsake->id, null, 2);
    $component->call('goToDetails');
    fillMinimalDetails($component);
    $component->call('submitDetails');

    $order = Order::where('store_id', $this->store->id)->first();

    expect($order)->not->toBeNull()
        ->and($order->status->value)->toBe('pending_payment')
        ->and($order->purchaser_email)->toBe('sam@example.com')
        ->and($order->deceased_first_name)->toBe('Pat')
        ->and($order->subtotal_cents)->toBe(100000 + 2 * 5000)
        ->and($order->items()->count())->toBe(2);
});

test('a failed payment attempt shows a friendly error and keeps the order for retry', function () {
    // No platform Stripe key configured — createPaymentIntent() must fail
    // gracefully rather than crashing with an uncaught SDK exception, and
    // the wizard should stay put so the family can try again.
    config(['services.stripe.test.secret' => null]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page']);
    $component->call('selectPackage', $this->package->id);
    $component->call('goToContainers');
    $component->call('goToAddons');
    $component->call('goToKeepsakes');
    $component->call('goToDetails');
    fillMinimalDetails($component);
    $component->call('submitDetails');

    expect($component->get('paymentError'))->not->toBeNull()
        ->and($component->get('step'))->toBe('details');

    expect(Order::count())->toBe(1);

    // Retrying must not create a second order for the same attempt.
    $component->call('submitDetails');
    expect(Order::count())->toBe(1);
});

test('a store with no Stripe account shows a friendly message instead of attempting payment', function () {
    $unconnectedStore = Store::factory()->create(); // no stripe_account_id
    actingAsTenant($unconnectedStore);
    $package = Product::factory()->for($unconnectedStore)->category(ProductCategory::Package)->create();

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page']);
    $component->call('selectPackage', $package->id);
    $component->call('goToContainers');
    $component->call('goToAddons');
    $component->call('goToKeepsakes');
    $component->call('goToDetails');
    fillMinimalDetails($component);
    $component->call('submitDetails');

    expect($component->get('paymentError'))->not->toBeNull();
    expect(Order::count())->toBe(0); // never even attempted to create an order
});

test('keepsake quantities in the cart survive a fresh mount of the component', function () {
    $first = Livewire::test('storefront.checkout-wizard', ['context' => 'page']);
    $first->call('setKeepsakeQty', $this->keepsake->id, null, 3);

    $second = Livewire::test('storefront.checkout-wizard', ['context' => 'page']);

    expect($second->get('keepsakeQty'))->toBe(["{$this->keepsake->id}-0" => 3]);
});

test('an a la carte store applies its base package automatically', function () {
    $this->store->update(['checkout_path' => StorePath::ALaCarte]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page']);

    expect($component->get('packageId'))->toBe($this->package->id);

    $component->call('goToContainers')->call('goToAddons')->call('goToKeepsakes')->call('goToDetails');

    $component->assertHasNoErrors();
    expect($component->get('step'))->toBe('details');
});

test('an a la carte store cannot switch to another package', function () {
    $this->store->update(['checkout_path' => StorePath::ALaCarte]);
    $other = Product::factory()->for($this->store)->category(ProductCategory::Package)->create();

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page']);

    $component->call('selectPackage', $other->id);

    expect($component->get('packageId'))->toBe($this->package->id);
});

test('a packages store lets the customer choose any package', function () {
    $other = Product::factory()->for($this->store)->category(ProductCategory::Package)->create();

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page']);

    $component->call('selectPackage', $other->id);

    expect($component->get('packageId'))->toBe($other->id);
});

test('a required container must be selected before continuing past the container step', function () {
    $this->store->update(['requires_container' => true]);
    Product::factory()->for($this->store)->category(ProductCategory::Container)->create();

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page']);
    $component->call('selectPackage', $this->package->id);
    $component->call('goToContainers');
    $component->assertSee('A cremation container is required to continue.');
    $component->call('goToAddons');

    $component->assertHasErrors('container');
    expect($component->get('step'))->toBe('containers');
});

test('selecting a required container allows the wizard to proceed', function () {
    $this->store->update(['requires_container' => true]);
    $container = Product::factory()->for($this->store)->category(ProductCategory::Container)->create();

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page']);
    $component->call('selectPackage', $this->package->id);
    $component->call('goToContainers');
    $component->call('selectContainer', $container->id);
    $component->call('goToAddons');

    $component->assertHasNoErrors();
    expect($component->get('step'))->toBe('addons');
});

test('a required container that the store does not sell does not block the wizard', function () {
    $this->store->update(['requires_container' => true]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page']);
    $component->call('selectPackage', $this->package->id);
    $component->call('goToContainers');
    $component->call('goToAddons');

    $component->assertHasNoErrors();
    expect($component->get('step'))->toBe('addons');
});

test('removing the package from the cart drawer clears the cart and returns to the start', function () {
    $container = Product::factory()->for($this->store)->category(ProductCategory::Container)->create();

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->call('selectContainer', $container->id)
        ->call('setKeepsakeQty', $this->keepsake->id, null, 2);

    Livewire::test('storefront.cart-drawer', ['store' => $this->store])
        ->call('removeLine', 'package')
        ->assertRedirect(route('storefront.start', ['store' => $this->store->slug]));

    $cart = new Cart($this->store);
    expect($cart->isEmpty())->toBeTrue();
});

test('the addons step and the keepsakes step show only their own products', function () {
    $addon = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Certified copies']);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page']);
    $component->call('selectPackage', $this->package->id);
    $component->call('goToContainers');
    $component->call('goToAddons');

    $component->assertSee('Certified copies')->assertDontSee($this->keepsake->name);

    $component->call('goToKeepsakes');

    $component->assertSee($this->keepsake->name)->assertDontSee('Certified copies');
});

test('included items are listed on the package card', function () {
    $this->package->update(['included_items' => ['Basic container', 'Cremation permit']]);

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->assertSeeInOrder(['Basic container', 'Cremation permit']);
});

test('the storefront header shows the store logo when one is uploaded', function () {
    $this->store->update(['brand_logo_path' => 'logos/example.png']);

    $this->get(route('storefront.start'))
        ->assertOk()
        ->assertSee($this->store->brandLogoUrl(), escape: false)
        ->assertSee('alt="'.e($this->store->name).'"', escape: false);
});

test('the chosen package is marked selected in a packages store', function () {
    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->assertDontSee('Selected')
        ->call('selectPackage', $this->package->id)
        ->assertSee('Selected');
});

test('an a la carte store does not mark its base package as selected', function () {
    $this->store->update(['checkout_path' => StorePath::ALaCarte]);

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->assertSet('packageId', $this->package->id)
        ->assertDontSee('Selected');
});

test('clicking an add-on card selects it and clicking again deselects it', function () {
    $addon = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['price_cents' => 2500]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id);

    $component->call('toggleExtra', $addon->id);
    expect((new Cart($this->store))->allLines()->get($addon->id.'-0')['quantity'])->toBe(1);

    $component->call('toggleExtra', $addon->id);
    expect((new Cart($this->store))->allLines()->has($addon->id.'-0'))->toBeFalse();
});

test('required add-ons cannot be deselected', function () {
    $addon = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['is_required' => true]);

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->call('goToAddons')
        ->call('toggleExtra', $addon->id);

    expect((new Cart($this->store))->allLines()->has($addon->id.'-0'))->toBeTrue();
});

test('only add-ons that allow multiple quantity show a quantity selector', function () {
    $single = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Viewing', 'allow_multiple_quantity' => false]);
    $multiple = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Flag case', 'allow_multiple_quantity' => true]);

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('toggleExtra', $single->id)
        ->call('toggleExtra', $multiple->id)
        ->call('goToContainers')
        ->call('goToAddons')
        ->assertDontSee('Increase quantity of Viewing')
        ->assertSee('Increase quantity of Flag case');
});

test('an add-on with a quantity selector shows its live total', function () {
    $addon = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create([
        'price_cents' => 2500,
        'allow_multiple_quantity' => true,
    ]);

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->call('goToAddons')
        ->call('toggleExtra', $addon->id)
        ->assertSee('Total: $25')
        ->call('setKeepsakeQty', $addon->id, null, 3)
        ->assertSee('Total: $75');
});

test('the embedded storefront has its own cart button since it has no header', function () {
    $this->get(route('storefront.embed', ['store' => $this->store->slug]))
        ->assertOk()
        ->assertSee(__('Open cart'))
        ->assertSeeLivewire('storefront.cart-drawer');
});

test('starting over from the embedded cart stays inside the embed', function () {
    (new Cart($this->store))->selectSlot($this->package);

    Livewire::test('storefront.cart-drawer', ['store' => $this->store, 'embedded' => true])
        ->call('startOver')
        ->assertRedirect(route('storefront.embed', ['store' => $this->store->slug]));
});

test('the embed session check reports the token of the session the browser sent', function () {
    $this->withSession(['_token' => 'kept-session-token'])
        ->getJson(route('storefront.embed.session-check', ['store' => $this->store->slug]))
        ->assertOk()
        ->assertExactJson(['token' => 'kept-session-token'])
        ->assertHeader('Cache-Control', 'no-store, private');
});

test('the embedded storefront can fall back to its own window when cookies are blocked', function () {
    $this->get(route('storefront.embed', ['store' => $this->store->slug]))
        ->assertOk()
        ->assertSeeHtml('id="tm-cookie-fallback" hidden')
        ->assertSee('Open our store in a new window')
        ->assertSeeHtml('href="'.route('storefront.start', ['store' => $this->store->slug]).'" target="_blank"')
        ->assertSee('\/embed\/session-check', escape: false);
});

test('the storefront header links back to the funeral home website, but the embed does not', function () {
    $this->store->update(['website_url' => 'https://riverside.example']);

    $this->get(route('storefront.start', ['store' => $this->store->slug]))
        ->assertOk()
        ->assertSee("Back to {$this->store->name} website")
        ->assertSeeHtml('href="https://riverside.example"');

    $this->get(route('storefront.embed', ['store' => $this->store->slug]))
        ->assertOk()
        ->assertDontSee("Back to {$this->store->name} website");
});

describe('a pre-need store', function () {
    beforeEach(function () {
        config(['services.stripe.test.secret' => null]);
        $this->store->update(['sale_type' => StoreSaleType::PreNeed]);
    });

    test('skips the timing question and orders as pre-need', function () {
        Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
            ->assertDontSee(OrderTiming::Immediate->label())
            ->assertDontSee(OrderTiming::Imminent->label());

        $component = preNeedDetailsStep($this->package)->set('arrangementFor', 'someone_else');
        fillMinimalDetails($component);
        $component->call('submitDetails');

        expect(Order::where('store_id', $this->store->id)->first())
            ->timing->toBe(OrderTiming::PreNeed)
            ->deceased_first_name->toBe('Pat')
            ->relationship_to_deceased->toBe('Adult child');
    });

    test('away from home protection comes last, under its own heading', function () {
        $this->store->update(['offers_away_from_home_protection' => true, 'away_from_home_protection_price_cents' => 39500]);
        $this->store->syncAwayFromHomeProtectionProduct();
        Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Obituary notice', 'section_heading' => 'Cash Advances']);
        Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Memorial service']);

        $sections = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
            ->call('selectPackage', $this->package->id)
            ->instance()->extraSections();

        expect($sections->pluck('heading')->all())->toBe([null, 'Cash Advances', 'Travel Protection'])
            ->and($sections->last()['products']->pluck('name')->all())->toBe(['Away from Home Protection']);
    });

    test('preselected away from home protection joins the cart only at the add-ons step, and removing it sticks', function () {
        $this->store->update([
            'offers_away_from_home_protection' => true,
            'away_from_home_protection_price_cents' => 39500,
            'preselect_away_from_home_protection' => true,
        ]);
        $this->store->syncAwayFromHomeProtectionProduct();
        $protection = $this->store->products()->where('is_away_from_home_protection', true)->sole();
        $protectionKey = $protection->id.'-0';

        $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
            ->call('selectPackage', $this->package->id)
            ->call('goToContainers');

        expect((new Cart($this->store))->allLines()->has($protectionKey))->toBeFalse();

        $component->call('goToAddons');

        expect((new Cart($this->store))->allLines()->has($protectionKey))->toBeTrue();

        $component->call('toggleExtra', $protection->id)
            ->call('backTo', 'containers')
            ->call('goToAddons');

        expect((new Cart($this->store))->allLines()->has($protectionKey))->toBeFalse();
    });

    test('offers away from home protection as an add-on, charged on the order', function () {
        $this->store->update(['offers_away_from_home_protection' => true, 'away_from_home_protection_price_cents' => 39500]);
        $this->store->syncAwayFromHomeProtectionProduct();
        $protection = $this->store->products()->where('is_away_from_home_protection', true)->sole();

        $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
            ->call('selectPackage', $this->package->id)
            ->call('goToContainers')
            ->call('goToAddons')
            ->assertSee('Away from Home Protection')
            ->assertSee('$395')
            ->call('toggleExtra', $protection->id)
            ->call('goToKeepsakes')
            ->call('goToDetails')
            ->set('arrangementFor', 'someone_else');
        fillMinimalDetails($component);
        $component->call('submitDetails');

        expect(Order::where('store_id', $this->store->id)->first()->items->firstWhere('product_id', $protection->id))
            ->name_snapshot->toBe('Away from Home Protection')
            ->unit_price_cents->toBe(39500);
    });

    test('asks who the arrangement is for', function () {
        $component = preNeedDetailsStep($this->package);
        fillMinimalDetails($component);

        $component->call('submitDetails')->assertHasErrors(['arrangementFor' => 'required']);
    });

    test('someone planning for themselves only gives their own details', function () {
        preNeedDetailsStep($this->package)
            ->set('arrangementFor', 'self')
            ->set('purchaserFirstName', 'Sam')
            ->set('purchaserLastName', 'Rivera')
            ->set('purchaserEmail', 'sam@example.com')
            ->set('purchaserPhone', '555-0100')
            ->call('submitDetails')
            ->assertHasNoErrors();

        expect(Order::where('store_id', $this->store->id)->first())
            ->deceased_first_name->toBe('Sam')
            ->deceased_last_name->toBe('Rivera')
            ->relationship_to_deceased->toBe('Self');
    });

    test('someone planning for another person must say who and how they are related', function () {
        preNeedDetailsStep($this->package)
            ->set('arrangementFor', 'someone_else')
            ->set('purchaserFirstName', 'Sam')
            ->set('purchaserLastName', 'Rivera')
            ->set('purchaserEmail', 'sam@example.com')
            ->set('purchaserPhone', '555-0100')
            ->call('submitDetails')
            ->assertHasErrors(['deceasedFirstName', 'deceasedLastName', 'relationshipToDeceased']);
    });
});

test('an at-need store never offers away from home protection', function () {
    $this->store->update(['offers_away_from_home_protection' => true, 'away_from_home_protection_price_cents' => 39500]);
    $this->store->syncAwayFromHomeProtectionProduct();

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->call('goToAddons')
        ->assertDontSee('Away from Home Protection');
});

test('an at-need store skips the timing question and orders as immediate', function () {
    config(['services.stripe.test.secret' => null]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->assertDontSee(OrderTiming::Immediate->label())
        ->assertDontSee(OrderTiming::Imminent->label())
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->call('goToAddons')
        ->call('goToKeepsakes')
        ->call('goToDetails');
    fillMinimalDetails($component);
    $component->call('submitDetails');

    expect(Order::where('store_id', $this->store->id)->first())
        ->timing->toBe(OrderTiming::Immediate);
});

test('urns start six at a time, widened by pages so the selected urn is never hidden', function () {
    Product::factory()->for($this->store)->category(ProductCategory::Urn)->count(14)->create();

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id);

    expect($component->instance()->initialUrnsShown())->toBe(6);

    $component->call('selectUrn', $component->instance()->urns()->values()[7]->id);

    expect($component->instance()->initialUrnsShown())->toBe(12);
});

test('the urn vault section only appears when the store offers urn vaults', function () {
    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers');

    $component->assertSee('Container & Urn')->assertDontSee('Urn vault');

    Product::factory()->for($this->store)->category(ProductCategory::UrnVault)->create(['name' => 'No Burial', 'price_cents' => 0]);

    $component->call('goToContainers')
        ->assertSee('Container, Urn & Vault')
        ->assertSee('Urn vault')
        ->assertSee('No Burial');
});

test('choosing an urn vault adds it to the cart in place of any earlier choice', function () {
    $noBurial = Product::factory()->for($this->store)->category(ProductCategory::UrnVault)->create(['price_cents' => 0]);
    $vault = Product::factory()->for($this->store)->category(ProductCategory::UrnVault)->create(['price_cents' => 45000]);

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->call('selectUrnVault', $vault->id)
        ->call('selectUrnVault', $noBurial->id)
        ->assertSet('urnVaultId', $noBurial->id);

    $lines = (new Cart($this->store))->allLines();
    expect($lines->get('urn_vault')['product_id'])->toBe($noBurial->id)
        ->and($lines->where('category', ProductCategory::UrnVault->value))->toHaveCount(1);
});

test('a required urn vault must be selected before continuing past the container step', function () {
    $this->store->update(['requires_urn_vault' => true]);
    $vault = Product::factory()->for($this->store)->category(ProductCategory::UrnVault)->create();

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->call('goToAddons');

    $component->assertHasErrors('urn_vault')->assertSet('step', 'containers');

    $component->call('selectUrnVault', $vault->id)->call('goToAddons');

    $component->assertHasNoErrors()->assertSet('step', 'addons');
});

test('a required urn vault cannot be cleared from the cart', function () {
    $this->store->update(['requires_urn_vault' => true]);
    $vault = Product::factory()->for($this->store)->category(ProductCategory::UrnVault)->create();
    $cart = new Cart($this->store);
    $cart->selectSlot($vault);

    $cart->removeAny('urn_vault');

    expect($cart->hasUrnVault())->toBeTrue();
});

test('a cart saved before urn vaults existed still loads', function () {
    session()->put("cart.{$this->store->id}", [
        'timing' => 'immediate',
        'location_id' => null,
        'package' => null,
        'container' => null,
        'urn' => null,
        'lines' => [],
        'declined_options' => [],
        'pending_order_id' => null,
    ]);

    $cart = new Cart($this->store);

    expect($cart->hasUrnVault())->toBeFalse()
        ->and($cart->isEmpty())->toBeTrue();
});

test('an order cannot be created without a required urn vault', function () {
    $this->store->update(['requires_urn_vault' => true]);
    Product::factory()->for($this->store)->category(ProductCategory::UrnVault)->create();
    $cart = new Cart($this->store);
    $cart->selectSlot($this->package);

    app(CheckoutService::class)->createOrder($this->store, $cart, [
        'purchaser_first_name' => 'Sam',
        'purchaser_last_name' => 'Rivera',
        'purchaser_email' => 'sam@example.com',
        'relationship_to_deceased' => 'Adult child',
        'deceased_first_name' => 'Pat',
        'deceased_last_name' => 'Rivera',
    ]);
})->throws(RuntimeException::class, 'An urn vault selection is required');

test('the first item in each category the store pre-selects is chosen, whatever its price', function () {
    $this->store->update(['preselect_container' => true, 'preselect_urn' => true, 'preselect_urn_vault' => true]);
    Product::factory()->for($this->store)->category(ProductCategory::Container)->create(['price_cents' => 0, 'sort_order' => 2]);
    $firstContainer = Product::factory()->for($this->store)->category(ProductCategory::Container)->create(['price_cents' => 30000, 'sort_order' => 1]);
    $firstUrn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 25000, 'sort_order' => 1]);
    Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 0, 'sort_order' => 2]);
    $noBurial = Product::factory()->for($this->store)->category(ProductCategory::UrnVault)->create(['price_cents' => 0, 'sort_order' => 1]);
    Product::factory()->for($this->store)->category(ProductCategory::UrnVault)->create(['price_cents' => 45000, 'sort_order' => 2]);

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->assertSet('containerId', $firstContainer->id)
        ->assertSet('urnId', $firstUrn->id)
        ->assertSet('urnVaultId', $noBurial->id);
});

test('only the categories the store pre-selects are chosen for the family', function () {
    $this->store->update(['preselect_urn_vault' => true]);
    Product::factory()->for($this->store)->category(ProductCategory::Container)->create(['price_cents' => 0]);
    Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 0]);
    $vault = Product::factory()->for($this->store)->category(ProductCategory::UrnVault)->create();

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->assertSet('containerId', null)
        ->assertSet('urnId', null)
        ->assertSet('urnVaultId', $vault->id);
});

test('a choice the family already made stands over the pre-selection', function () {
    $this->store->update(['preselect_urn_vault' => true]);
    Product::factory()->for($this->store)->category(ProductCategory::UrnVault)->create(['sort_order' => 1]);
    $vault = Product::factory()->for($this->store)->category(ProductCategory::UrnVault)->create(['sort_order' => 2]);

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->call('selectUrnVault', $vault->id)
        ->call('backTo', 'timing')
        ->call('goToContainers')
        ->assertSet('urnVaultId', $vault->id);
});

test('the step bar links back to completed steps but never forward', function () {
    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->call('goToAddons')
        ->assertSeeHtml('wire:click="backTo(\'timing\')"')
        ->assertSeeHtml('wire:click="backTo(\'containers\')"')
        ->assertDontSeeHtml('wire:click="backTo(\'addons\')"')
        ->assertDontSeeHtml('wire:click="backTo(\'keepsakes\')"');

    $component->call('backTo', 'details')->assertSet('step', 'addons');
    $component->call('backTo', 'containers')->assertSet('step', 'containers');
});

test('add-ons are grouped under their section headings, with unheaded items first', function () {
    $this->store->update(['settings' => [...($this->store->settings ?? []), 'product_sort' => [ProductCategory::Addon->value => 'name']]]);
    Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Memorial video', 'section_heading' => 'Memorial Services']);
    Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Airport transfer', 'section_heading' => 'Transportation']);
    Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Celebration of life', 'section_heading' => 'Memorial Services']);
    Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Witness cremation']);

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->call('goToAddons')
        ->assertSeeInOrder(['Witness cremation', 'Transportation', 'Airport transfer', 'Memorial Services', 'Celebration of life', 'Memorial video']);
});

test('the family provided urn is always the last option, can be chosen, and is never pre-selected', function () {
    $this->store->update([
        'offers_family_provided_urn' => true,
        'preselect_urn' => true,
        'settings' => [...($this->store->settings ?? []), 'product_sort' => [ProductCategory::Urn->value => 'price']],
    ]);
    $this->store->syncFamilyProvidedProducts();
    $familyUrn = $this->store->products()->where('is_family_provided', true)->sole();
    $urn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 15000]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->assertSet('urnId', $urn->id)
        ->assertSeeInOrder([$urn->name, 'Family Provided Urn', 'This urn must be brought to the facility']);

    expect($component->instance()->urns()->pluck('id')->all())->toBe([$urn->id, $familyUrn->id]);

    $component->call('selectUrn', $familyUrn->id)->assertSet('urnId', $familyUrn->id);
});

test('the family provided urn can show 6th, as the last of the first page of urns', function () {
    $this->store->update([
        'offers_family_provided_urn' => true,
        'shows_family_provided_urn_sixth' => true,
        'settings' => [...($this->store->settings ?? []), 'product_sort' => [ProductCategory::Urn->value => 'price']],
    ]);
    $this->store->syncFamilyProvidedProducts();
    $familyUrn = $this->store->products()->where('is_family_provided', true)->sole();
    $urnIds = collect(range(1, 7))
        ->map(fn (int $position) => Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => $position * 1000])->id);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers');

    expect($component->instance()->urns()->pluck('id')->all())
        ->toBe([...$urnIds->take(5), $familyUrn->id, ...$urnIds->slice(5)]);
});

test('a family provided urn set to show 6th is last when there are fewer than 6 urns', function () {
    $this->store->update(['offers_family_provided_urn' => true, 'shows_family_provided_urn_sixth' => true]);
    $this->store->syncFamilyProvidedProducts();
    $familyUrn = $this->store->products()->where('is_family_provided', true)->sole();
    $urn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create();

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers');

    expect($component->instance()->urns()->pluck('id')->all())->toBe([$urn->id, $familyUrn->id]);
});

test('a charged family provided urn shows its price and the urn disclosure, and the charge reaches the order', function () {
    $this->store->update([
        'offers_family_provided_urn' => true,
        'charges_for_family_provided_urn' => true,
        'family_provided_urn_price_cents' => 12500,
    ]);
    $this->store->syncFamilyProvidedProducts();
    $familyUrn = $this->store->products()->where('is_family_provided', true)->sole();

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->assertSeeInOrder([
            'The price of our urns includes the $125 processing, placement, and care of the cremated remains into the urn.',
            'Family Provided Urn',
            'The charge is for the processing, placement, and care of the cremated remains into the urn.',
            '$125',
        ])
        ->call('selectUrn', $familyUrn->id);

    $cart = new Cart($this->store);
    $order = app(CheckoutService::class)->createOrder($this->store, $cart, [
        'purchaser_first_name' => 'Sam',
        'purchaser_last_name' => 'Rivera',
        'purchaser_email' => 'sam@example.com',
        'relationship_to_deceased' => 'Adult child',
        'deceased_first_name' => 'Pat',
        'deceased_last_name' => 'Rivera',
    ]);

    expect($order->items()->where('product_id', $familyUrn->id)->sole()->total_price_cents)->toBe(12500)
        ->and($order->subtotal_cents)->toBe($this->package->price_cents + 12500);
});

test('products a package hides are not offered while it is selected', function () {
    $hiddenUrn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['name' => 'Hidden Urn']);
    $shownUrn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['name' => 'Shown Urn']);
    $hiddenAddon = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Hidden Service', 'is_required' => true]);
    $otherPackage = Product::factory()->for($this->store)->category(ProductCategory::Package)->create();
    $this->package->hiddenProducts()->attach([$hiddenUrn->id, $hiddenAddon->id, $this->keepsake->id]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->call('selectUrn', $hiddenUrn->id)
        ->assertSet('urnId', null)
        ->call('goToAddons');

    expect($component->instance()->urns()->pluck('id')->all())->toBe([$shownUrn->id])
        ->and($component->instance()->extras())->toBeEmpty()
        ->and($component->instance()->keepsakes())->toBeEmpty()
        ->and((new Cart($this->store))->allLines()->pluck('product_id'))->not->toContain($hiddenAddon->id);

    $component->call('selectPackage', $otherPackage->id);

    expect($component->instance()->urns()->pluck('id')->all())->toBe([$hiddenUrn->id, $shownUrn->id]);
});

test('the urn disclosure is not shown when the family provided urn is free', function () {
    $this->store->update(['offers_family_provided_urn' => true]);
    $this->store->syncFamilyProvidedProducts();

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->assertSee('Family Provided Urn')
        ->assertSee('Most urns are available to be engraved. Overnight shipping, engraving, and ornamentation are included.')
        ->assertSee('Additional colors and styles are available that are not shown on our website.')
        ->assertDontSee('The price of our urns includes');
});

test('switching to a package with an urn allowance clears the urn and never offers the family provided urn', function () {
    $this->store->update(['offers_family_provided_urn' => true]);
    $this->store->syncFamilyProvidedProducts();
    $familyUrn = $this->store->products()->where('is_family_provided', true)->sole();
    $cheapUrn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 5000]);
    $coveredUrn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 30000]);
    $premium = Product::factory()->for($this->store)->category(ProductCategory::Package)->create([
        'urn_allowance_cents' => 20000,
        'hide_options_below_allowance' => true,
    ]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('selectUrn', $cheapUrn->id)
        ->call('selectPackage', $premium->id)
        ->assertSet('urnId', null);

    expect($component->instance()->urns()->pluck('id')->all())->toBe([$coveredUrn->id])->not->toContain($familyUrn->id);
});

test('urns show what they cost on top of the package urn allowance', function () {
    $coveredUrn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['name' => 'Covered urn', 'price_cents' => 20000]);
    $upgradeUrn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['name' => 'Upgrade urn', 'price_cents' => 35000]);
    $this->package->update(['urn_allowance_cents' => 20000]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('goToContainers')
        ->assertSeeInOrder(['Covered urn', 'Included', 'Upgrade urn', '+ $150'])
        ->assertDontSee('$350');

    expect($component->instance()->slotPriceLabel($coveredUrn, 'urn'))->toBe('Included')
        ->and($component->instance()->slotPriceLabel($upgradeUrn, 'urn'))->toBe('+ $150');
});

test('the family provided urn is not offered when the package has an urn allowance', function () {
    $this->store->update(['offers_family_provided_urn' => true, 'offers_family_provided_container' => true]);
    $this->store->syncFamilyProvidedProducts();
    $familyUrn = $this->store->products()->where('is_family_provided', true)->where('category', ProductCategory::Urn)->sole();
    $familyContainer = $this->store->products()->where('is_family_provided', true)->where('category', ProductCategory::Container)->sole();
    $urn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 30000]);
    $premium = Product::factory()->for($this->store)->category(ProductCategory::Package)->create(['urn_allowance_cents' => 20000]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->package->id)
        ->call('selectUrn', $familyUrn->id)
        ->call('selectPackage', $premium->id)
        ->assertSet('urnId', null);

    expect($component->instance()->urns()->pluck('id')->all())->toBe([$urn->id])
        ->and($component->instance()->containers()->pluck('id')->all())->toBe([$familyContainer->id]);

    $component->call('selectUrn', $familyUrn->id)->assertSet('urnId', null);
});

test('a required urn does not block an order when the only urn is a family provided one the package hides', function () {
    $this->store->update(['requires_urn' => true, 'offers_family_provided_urn' => true]);
    $this->store->syncFamilyProvidedProducts();
    $this->package->update(['urn_allowance_cents' => 20000]);
    $cart = new Cart($this->store);
    $cart->selectSlot($this->package->fresh());

    $order = app(CheckoutService::class)->createOrder($this->store, $cart, [
        'purchaser_first_name' => 'Sam',
        'purchaser_last_name' => 'Rivera',
        'purchaser_email' => 'sam@example.com',
        'relationship_to_deceased' => 'Adult child',
        'deceased_first_name' => 'Pat',
        'deceased_last_name' => 'Rivera',
    ]);

    expect($order->exists)->toBeTrue();
});
