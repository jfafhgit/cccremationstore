<?php

use App\Enums\ProductCategory;
use App\Enums\StorePath;
use App\Models\Product;
use App\Models\Store;
use App\Services\Cart;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->store = Store::factory()->create(['suggests_package_savings' => true]);
    actingAsTenant($this->store);

    $this->simple = Product::factory()->for($this->store)->create(['name' => 'Simple', 'price_cents' => 100000]);
    $this->memorial = Product::factory()->for($this->store)->create(['name' => 'Memorial', 'price_cents' => 150000]);

    $this->service = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Memorial service', 'price_cents' => 80000]);
    $this->obituary = Product::factory()->for($this->store)->category(ProductCategory::Addon)->create(['name' => 'Obituary', 'price_cents' => 30000]);

    $this->memorial->includedProducts()->attach([
        $this->service->id => ['included_quantity' => 1],
        $this->obituary->id => ['included_quantity' => 1],
    ]);
});

function addonsStepWith(Product $package, Product ...$addons): Testable
{
    $component = Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('selectPackage', $package->id)
        ->call('goToContainers')
        ->call('goToAddons');

    foreach ($addons as $addon) {
        $component->call('toggleExtra', $addon->id);
    }

    return $component;
}

test('a higher package that costs less is suggested with what it covers', function () {
    $cart = new Cart($this->store);
    $cart->selectPackage($this->simple);
    $cart->addLine($this->service);
    $cart->addLine($this->obituary);

    $suggestion = $cart->packageSavings(collect([$this->simple, $this->memorial]));

    expect($suggestion['package']->id)->toBe($this->memorial->id)
        ->and($suggestion['savings_cents'])->toBe(60000)
        ->and($suggestion['covered_names'])->toBe(['Memorial service', 'Obituary']);
});

test('a higher package that costs the same is suggested', function () {
    $this->memorial->update(['price_cents' => 180000]);
    $cart = new Cart($this->store);
    $cart->selectPackage($this->simple);
    $cart->addLine($this->service);

    $suggestion = $cart->packageSavings(collect([$this->memorial]));

    expect($suggestion['savings_cents'])->toBe(0)
        ->and($suggestion['covered_names'])->toBe(['Memorial service']);
});

test('a higher package that costs more is not suggested', function () {
    $cart = new Cart($this->store);
    $cart->selectPackage($this->simple);
    $cart->addLine($this->obituary);

    expect($cart->packageSavings(collect([$this->memorial])))->toBeNull();
});

test('the package that saves the most is suggested', function () {
    $premier = Product::factory()->for($this->store)->create(['name' => 'Premier', 'price_cents' => 120000]);
    $premier->includedProducts()->attach([
        $this->service->id => ['included_quantity' => 1],
        $this->obituary->id => ['included_quantity' => 1],
    ]);
    $cart = new Cart($this->store);
    $cart->selectPackage($this->simple);
    $cart->addLine($this->service);
    $cart->addLine($this->obituary);

    $suggestion = $cart->packageSavings(collect([$this->memorial, $premier]));

    expect($suggestion['package']->id)->toBe($premier->id)
        ->and($suggestion['savings_cents'])->toBe(90000);
});

test('a package that hides something the family chose is not suggested', function () {
    $keepsake = Product::factory()->for($this->store)->category(ProductCategory::Keepsake)->create(['price_cents' => 5000]);
    $this->memorial->hiddenProducts()->attach($keepsake);
    $cart = new Cart($this->store);
    $cart->selectPackage($this->simple);
    $cart->addLine($this->service);
    $cart->addLine($this->obituary);
    $cart->addLine($keepsake);

    expect($cart->packageSavings(collect([$this->memorial])))->toBeNull();
});

test('working out a suggestion leaves the saved cart unchanged', function () {
    $cart = new Cart($this->store);
    $cart->selectPackage($this->simple);
    $cart->addLine($this->service);
    $cart->addLine($this->obituary);

    $cart->packageSavings(collect([$this->memorial]));

    $saved = new Cart($this->store);
    expect($saved->state()['package']['product_id'])->toBe($this->simple->id)
        ->and($saved->subtotalCents())->toBe(210000);
});

test('switching packages keeps the container and every quantity the family chose', function () {
    $container = Product::factory()->for($this->store)->category(ProductCategory::Container)->create(['price_cents' => 20000]);
    $keepsake = Product::factory()->for($this->store)->category(ProductCategory::Keepsake)->create(['price_cents' => 5000]);
    $cart = new Cart($this->store);
    $cart->selectPackage($this->simple);
    $cart->selectSlot($container);
    $cart->addLine($this->service);
    $cart->addLine($keepsake, quantity: 2);

    $cart->switchPackageKeepingSelections($this->memorial);

    $saved = new Cart($this->store);
    expect($saved->state()['package']['product_id'])->toBe($this->memorial->id)
        ->and($saved->state()['container']['product_id'])->toBe($container->id)
        ->and($saved->allLines()->get($keepsake->id.'-0')['quantity'])->toBe(2)
        ->and($saved->subtotalCents())->toBe(150000 + 20000 + 2 * 5000);
});

test('the add-ons step offers the cheaper package and switches to it without losing selections', function () {
    $component = addonsStepWith($this->simple, $this->service, $this->obituary)
        ->assertSee('The Memorial package would cost $600.00 less')
        ->assertSee('It includes Memorial service and Obituary');

    $component->call('switchToSuggestedPackage');

    $component->assertSet('packageId', $this->memorial->id)
        ->assertSee('You\'re now on the Memorial package.')
        ->assertDontSee('would cost $600.00 less');
    expect((new Cart($this->store))->subtotalCents())->toBe(150000);
});

test('the note says when a higher package costs the same', function () {
    $this->memorial->update(['price_cents' => 180000]);

    addonsStepWith($this->simple, $this->service)
        ->assertSee('The Memorial package would cost the same');
});

test('a dismissed suggestion is not shown again', function () {
    $component = addonsStepWith($this->simple, $this->service, $this->obituary)
        ->assertSee('would cost $600.00 less');

    $component->call('dismissPackageSuggestion');

    $component->assertDontSee('would cost $600.00 less');
    expect((new Cart($this->store))->state()['package']['product_id'])->toBe($this->simple->id);
});

test('the keepsakes step also shows the note', function () {
    addonsStepWith($this->simple, $this->service, $this->obituary)
        ->call('goToKeepsakes')
        ->assertSee('The Memorial package would cost $600.00 less');
});

test('no note is shown when the store does not suggest package savings', function () {
    $this->store->update(['suggests_package_savings' => false]);

    addonsStepWith($this->simple, $this->service, $this->obituary)
        ->assertDontSee('would cost $600.00 less');
});

test('no note is shown in a pure a la carte store', function () {
    $this->store->update(['checkout_path' => StorePath::ALaCarte]);

    Livewire::test('storefront.checkout-wizard', ['context' => 'page'])
        ->call('goToContainers')
        ->call('goToAddons')
        ->call('toggleExtra', $this->service->id)
        ->call('toggleExtra', $this->obituary->id)
        ->assertSet('packageId', $this->simple->id)
        ->assertDontSee('Memorial package would cost');
});
