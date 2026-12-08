<?php

use App\Enums\ProductCategory;
use App\Models\Product;
use App\Models\Store;
use App\Services\Cart;
use App\Services\CheckoutService;
use Livewire\Livewire;

beforeEach(function () {
    $this->store = Store::factory()->stripeConnected()->create(['tax_rate_bps' => 1000]);
    actingAsTenant($this->store);

    $this->basic = Product::factory()->for($this->store)->create(['name' => 'Basic', 'price_cents' => 100000]);
    $this->premium = Product::factory()->for($this->store)->create(['name' => 'Premium', 'price_cents' => 300000]);

    $this->certificates = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create([
        'name' => 'Death certificates',
        'price_cents' => 25000,
        'per_unit_price_cents' => 1500,
        'per_unit_label' => 'copy',
        'is_taxable' => false,
    ]);
    $this->memorial = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create([
        'name' => 'Memorial service',
        'price_cents' => 80000,
        'is_taxable' => false,
    ]);

    $this->premium->includedProducts()->attach([
        $this->certificates->id => ['included_quantity' => 2],
        $this->memorial->id => ['included_quantity' => 1],
    ]);

    $this->certificatesKey = $this->certificates->id.'-0';
    $this->memorialKey = $this->memorial->id.'-0';
});

test('a package adds its included items at no charge', function () {
    $cart = new Cart($this->store);
    $cart->selectSlot($this->premium);

    $lines = $cart->allLines();

    expect($lines->get($this->certificatesKey)['quantity'])->toBe(2)
        ->and($lines->get($this->memorialKey)['quantity'])->toBe(1)
        ->and($cart->subtotalCents())->toBe(300000);
});

test('units beyond the included quantity are charged without the base fee', function () {
    $cart = new Cart($this->store);
    $cart->selectSlot($this->premium);
    $cart->updateLineQuantity($this->certificatesKey, 5);

    expect($cart->subtotalCents())->toBe(300000 + 3 * 1500);
});

test('included units cannot be removed', function () {
    $cart = new Cart($this->store);
    $cart->selectSlot($this->premium);

    $cart->updateLineQuantity($this->certificatesKey, 0);
    $cart->removeAny($this->memorialKey);

    $lines = (new Cart($this->store))->allLines();

    expect($lines->get($this->certificatesKey)['quantity'])->toBe(2)
        ->and($lines->get($this->memorialKey)['quantity'])->toBe(1);
});

test('removing an included item drops only the extras added on top', function () {
    $cart = new Cart($this->store);
    $cart->selectSlot($this->premium);
    $cart->updateLineQuantity($this->certificatesKey, 4);

    $cart->removeAny($this->certificatesKey);

    expect($cart->allLines()->get($this->certificatesKey)['quantity'])->toBe(2);
});

test('an item already in the cart is not charged again when an upgraded package includes it', function () {
    $cart = new Cart($this->store);
    $cart->selectSlot($this->basic);
    $cart->addLine($this->memorial);

    $cart->selectSlot($this->premium);

    expect($cart->allLines()->get($this->memorialKey)['quantity'])->toBe(1)
        ->and($cart->subtotalCents())->toBe(300000);
});

test('switching away from a package removes its inclusions but keeps what the customer chose', function () {
    $cart = new Cart($this->store);
    $cart->selectSlot($this->basic);
    $cart->addLine($this->certificates, null, 3);

    $cart->selectSlot($this->premium);
    expect($cart->allLines()->get($this->certificatesKey)['quantity'])->toBe(3);

    $cart->selectSlot($this->basic);

    $lines = $cart->allLines();
    expect($lines->get($this->certificatesKey)['quantity'])->toBe(3)
        ->and($lines->has($this->memorialKey))->toBeFalse()
        ->and($cart->subtotalCents())->toBe(100000 + 25000 + 3 * 1500);
});

test('extras added under a package are kept when switching away from it', function () {
    $cart = new Cart($this->store);
    $cart->selectSlot($this->premium);
    $cart->updateLineQuantity($this->certificatesKey, 4);

    $cart->selectSlot($this->basic);

    expect($cart->allLines()->get($this->certificatesKey)['quantity'])->toBe(2);
});

test('a required item the package includes is not charged', function () {
    $this->memorial->update(['is_required' => true]);

    $cart = new Cart($this->store);
    $cart->ensureRequiredLines();
    $cart->selectSlot($this->premium);
    $cart->ensureRequiredLines();

    expect($cart->allLines()->get($this->memorialKey)['quantity'])->toBe(1)
        ->and($cart->subtotalCents())->toBe(300000);
});

test('the package allowance is credited against the selected urn, which is still taxed at its full price', function () {
    $this->premium->update(['urn_allowance_cents' => 20000, 'taxable_amount_cents' => 0, 'is_taxable' => false]);
    $urn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 35000, 'is_taxable' => true]);
    $budgetUrn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 15000, 'is_taxable' => true]);

    $cart = new Cart($this->store);
    $cart->selectSlot($this->premium->fresh());
    $cart->selectSlot($urn);

    expect($cart->lineTotalCents($cart->allLines()->get('urn')))->toBe(15000)
        ->and($cart->taxCents())->toBe(3500);

    $cart->selectSlot($budgetUrn);

    expect($cart->lineTotalCents($cart->allLines()->get('urn')))->toBe(0)
        ->and($cart->taxCents())->toBe(1500);
});

test('an included taxable item is taxed at its regular price', function () {
    $this->premium->update(['taxable_amount_cents' => 0, 'is_taxable' => false]);
    $keepsake = Product::factory()->for($this->store)->category(ProductCategory::Keepsake)->create(['price_cents' => 5000, 'is_taxable' => true]);
    $this->premium->includedProducts()->attach($keepsake->id, ['included_quantity' => 1]);

    $cart = new Cart($this->store);
    $cart->selectSlot($this->premium->fresh());
    $cart->updateLineQuantity($keepsake->id.'-0', 2);

    expect($cart->subtotalCents())->toBe(300000 + 5000)
        ->and($cart->taxCents())->toBe(1000);
});

test('the allowance follows the package when the package changes after the urn is chosen', function () {
    $this->premium->update(['urn_allowance_cents' => 20000]);
    $urn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 35000]);

    $cart = new Cart($this->store);
    $cart->selectSlot($this->basic);
    $cart->selectSlot($urn);
    expect($cart->lineTotalCents($cart->allLines()->get('urn')))->toBe(35000);

    $cart->selectSlot($this->premium->fresh());
    expect($cart->lineTotalCents($cart->allLines()->get('urn')))->toBe(15000);
});

test('included quantities and allowances are snapshotted on the order', function () {
    $this->premium->update(['urn_allowance_cents' => 20000]);
    $urn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 35000, 'is_taxable' => false]);

    $cart = new Cart($this->store);
    $cart->selectSlot($this->premium->fresh());
    $cart->selectSlot($urn);
    $cart->updateLineQuantity($this->certificatesKey, 3);

    $order = app(CheckoutService::class)->createOrder($this->store, $cart, [
        'purchaser_first_name' => 'Sam',
        'purchaser_last_name' => 'Rivera',
        'purchaser_email' => 'sam@example.com',
        'relationship_to_deceased' => 'Adult child',
        'deceased_first_name' => 'Pat',
        'deceased_last_name' => 'Rivera',
    ]);

    $certificatesItem = $order->items->firstWhere('product_id', $this->certificates->id);
    $urnItem = $order->items->firstWhere('product_id', $urn->id);

    expect($certificatesItem->only(['quantity', 'included_quantity', 'total_price_cents']))
        ->toBe(['quantity' => 3, 'included_quantity' => 2, 'total_price_cents' => 1500])
        ->and($urnItem->only(['allowance_cents', 'total_price_cents']))
        ->toBe(['allowance_cents' => 20000, 'total_price_cents' => 15000])
        ->and($order->subtotal_cents)->toBe(300000 + 1500 + 15000);
});

test('the cart shows a no-cost package item as included rather than $0.00', function () {
    $temporaryUrn = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Temporary urn', 'price_cents' => 0]);
    $this->premium->includedProducts()->attach($temporaryUrn->id, ['included_quantity' => 1]);

    (new Cart($this->store))->selectSlot($this->premium->fresh());

    Livewire::test('storefront.cart-drawer', ['store' => $this->store])
        ->assertSeeInOrder(['Temporary urn', 'Included'])
        ->assertDontSee('$0.00');
});

test('the cart shows an allowance as a discount and only the extra units of a base-fee item', function () {
    $this->premium->update(['urn_allowance_cents' => 20000]);
    $urn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 35000]);

    $cart = new Cart($this->store);
    $cart->selectSlot($this->premium->fresh());
    $cart->selectSlot($urn);
    $cart->updateLineQuantity($this->certificatesKey, 3);

    Livewire::test('storefront.cart-drawer', ['store' => $this->store])
        ->assertSeeInOrder(['$350.00', 'Package allowance', '−$200.00'])
        ->assertSeeInOrder(['Death certificates', '$15.00 per additional copy', '$15.00'])
        ->assertDontSee('$295.00')
        ->assertDontSee('included with package')
        ->assertDontSee('−$280.00');
});

test('the cart shows an item the package fully includes as just included', function () {
    (new Cart($this->store))->selectSlot($this->premium);

    Livewire::test('storefront.cart-drawer', ['store' => $this->store])
        ->assertSeeInOrder(['Death certificates', 'Included', 'Memorial service', 'Included'])
        ->assertDontSee('$800.00')
        ->assertDontSee('$280.00')
        ->assertDontSee('included with package');
});

test('an urn the allowance fully covers is not pre-selected unless the store pre-selects urns', function () {
    $this->premium->update(['urn_allowance_cents' => 20000]);
    Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 20000]);

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->premium->id)
        ->call('goToContainers')
        ->assertSet('urnId', null);
});

test('a package can hide urns priced below its allowance', function () {
    $this->premium->update(['urn_allowance_cents' => 20000, 'hide_options_below_allowance' => true]);
    $cheapUrn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 5000]);
    $coveredUrn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 20000]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->premium->id);

    expect($component->instance()->urns()->pluck('id')->all())->toBe([$coveredUrn->id]);

    $component->call('selectUrn', $cheapUrn->id);
    expect((new Cart($this->store))->hasUrn())->toBeFalse();
});

test('every urn is shown when the allowance would hide them all', function () {
    $this->premium->update(['urn_allowance_cents' => 90000, 'hide_options_below_allowance' => true]);
    Product::factory()->for($this->store)->category(ProductCategory::Urn)->count(2)->sequence(['slug' => 'urn-a'], ['slug' => 'urn-b'])->create(['price_cents' => 5000]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->premium->id);

    expect($component->instance()->urns())->toHaveCount(2);
});

test('switching to a different package starts the cart over', function () {
    $urn = Product::factory()->for($this->store)->category(ProductCategory::Urn)->create(['price_cents' => 5000]);
    $flowers = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Flower arrangement']);
    $flowersKey = $flowers->id.'-0';

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->basic->id)
        ->call('selectUrn', $urn->id)
        ->call('toggleExtra', $flowers->id)
        // Choosing the same package again keeps everything.
        ->call('selectPackage', $this->basic->id)
        ->assertSet('urnId', $urn->id);

    expect((new Cart($this->store))->allLines()->has($flowersKey))->toBeTrue();

    $component->call('selectPackage', $this->premium->id)
        ->assertSet('urnId', null);

    $cart = new Cart($this->store);

    expect($cart->hasUrn())->toBeFalse()
        ->and($cart->allLines()->has($flowersKey))->toBeFalse()
        ->and($cart->includedQuantity($this->memorialKey))->toBe(1)
        ->and($cart->state()['package']['product_id'])->toBe($this->premium->id);
});

test('the addons step leaves out items the package includes', function () {
    $flowers = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Flower arrangement']);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->premium->id)
        ->call('goToContainers')
        ->call('goToAddons');

    expect($component->instance()->extras()->pluck('id')->all())->toBe([$flowers->id]);

    $component->call('selectPackage', $this->basic->id);

    expect($component->instance()->extras()->pluck('id')->all())->toEqualCanonicalizing([$this->certificates->id, $this->memorial->id, $flowers->id]);
});

test('the addons step still shows an included item whose quantity can be changed, starting from the included amount', function () {
    $this->certificates->update(['allow_multiple_quantity' => true]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->premium->id)
        ->call('goToContainers')
        ->call('goToAddons');

    expect($component->instance()->extras()->pluck('id')->all())->toBe([$this->certificates->id]);

    $component->assertSee('Increase quantity of Death certificates')
        ->call('setKeepsakeQty', $this->certificates->id, null, 3)
        ->call('setKeepsakeQty', $this->certificates->id, null, 1);

    expect((new Cart($this->store))->allLines()->get($this->certificatesKey)['quantity'])->toBe(2);
});

test('the package card lists its included products alongside its typed-in items alphabetically', function () {
    $this->premium->update(['included_items' => ['Transportation', 'Cremation permit']]);
    $inactive = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Archived service', 'is_active' => false]);
    $this->premium->includedProducts()->attach($inactive->id);

    expect($this->premium->fresh()->includedItemsList())
        ->toBe(['Cremation permit', 'Death certificates (2)', 'Memorial service', 'Transportation']);

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->assertSeeInOrder(['Cremation permit', 'Death certificates (2)', 'Memorial service', 'Transportation']);
});

test('a package that includes a per-unit item with 0 units covers only its base fee', function () {
    $this->basic->includedProducts()->attach($this->certificates->id, ['included_quantity' => 0]);

    $cart = new Cart($this->store);
    $cart->selectSlot($this->basic);

    expect($cart->allLines()->has($this->certificatesKey))->toBeFalse();

    $cart->addLine($this->certificates, null, 3);

    expect($cart->lineTotalCents($cart->allLines()->get($this->certificatesKey)))->toBe(3 * 1500)
        ->and($cart->subtotalCents())->toBe(100000 + 3 * 1500);

    $cart->selectSlot(Product::factory()->for($this->store)->create(['price_cents' => 50000]));

    expect($cart->lineTotalCents($cart->allLines()->get($this->certificatesKey)))->toBe(25000 + 3 * 1500);
});

test('a base fee covered by a package is left off the cart and order instead of shown as a discount', function () {
    $this->basic->includedProducts()->attach($this->certificates->id, ['included_quantity' => 0]);

    $cart = new Cart($this->store);
    $cart->selectSlot($this->basic);
    $cart->addLine($this->certificates, null, 2);

    Livewire::test('storefront.cart-drawer', ['store' => $this->store])
        ->assertSee('$30.00')
        ->assertDontSee('$250.00')
        ->assertDontSee('Included with package');

    $order = app(CheckoutService::class)->createOrder($this->store, $cart, [
        'purchaser_first_name' => 'Sam',
        'purchaser_last_name' => 'Rivera',
        'purchaser_email' => 'sam@example.com',
        'relationship_to_deceased' => 'Adult child',
        'deceased_first_name' => 'Pat',
        'deceased_last_name' => 'Rivera',
    ]);

    $certificatesItem = $order->items->firstWhere('product_id', $this->certificates->id);

    expect($certificatesItem->total_price_cents)->toBe(3000)
        ->and($certificatesItem->regularTotalCents())->toBe(3000)
        ->and($certificatesItem->discountCents())->toBe(0);
});

test('the wizard and package card show when only the service fee is included', function () {
    $this->certificates->update(['allow_multiple_quantity' => true]);
    $this->basic->includedProducts()->attach($this->certificates->id, ['included_quantity' => 0]);

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->assertSee('Death certificates (service fee)')
        ->call('selectPackage', $this->basic->id)
        ->call('goToContainers')
        ->call('goToAddons')
        ->assertSee('Service fee included, then $15.00 per copy');
});

test('when only the service fee is included the family must choose how many they need', function () {
    $this->certificates->update(['allow_multiple_quantity' => true]);
    $this->basic->includedProducts()->attach($this->certificates->id, ['included_quantity' => 0]);

    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $this->basic->id)
        ->call('goToContainers')
        ->call('goToAddons')
        ->assertSee('How many do you need?')
        ->assertSee('Increase quantity of Death certificates');

    expect($component->instance()->canToggleExtra($this->certificates))->toBeFalse();

    $component->call('goToKeepsakes')
        ->assertHasErrors("options.{$this->certificates->id}")
        ->assertSee('Please choose how many Death certificates you need.')
        ->assertSet('step', 'addons')
        ->call('setKeepsakeQty', $this->certificates->id, null, 3)
        ->call('goToKeepsakes')
        ->assertHasNoErrors()
        ->assertSet('step', 'keepsakes');

    $cart = new Cart($this->store);

    expect($cart->lineTotalCents($cart->allLines()->get($this->certificatesKey)))->toBe(3 * 1500);
});
