<?php

use App\Enums\ProductCategory;
use App\Enums\StoreUserRole;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create();
    $this->actingAs($this->admin);
});

test('guests cannot reach the admin area', function () {
    // beforeEach signs in an admin; drop that session to act as a guest.
    auth()->forgetGuards();

    $this->get('/admin/stores')->assertRedirect('/login');
});

test('an authenticated admin can see the stores list', function () {
    Store::factory()->count(2)->create();

    $this->get('/admin/stores')->assertOk();
});

test('an admin can create a new store', function () {
    // Setting the "name" property triggers updatedName() automatically,
    // which derives the slug — calling that hook directly isn't allowed.
    $component = Livewire::test('pages::admin.stores.index');
    $component->set('name', 'Riverside Cremation Care');
    $component->call('createStore');

    $component->assertHasNoErrors();

    $store = Store::where('name', 'Riverside Cremation Care')->first();
    expect($store)->not->toBeNull()
        ->and($store->status->value)->toBe('draft')
        ->and($store->slug)->toBe('riverside-cremation-care');
});

test('the store page shows a staff login link to copy', function () {
    $store = Store::factory()->create(['slug' => 'riverside']);

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->assertSee(route('portal.login', ['store' => 'riverside']));
});

test('the store page shows the storefront link and embed code to copy', function () {
    $store = Store::factory()->create(['slug' => 'riverside']);

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->assertSee(route('storefront.start', ['store' => 'riverside']))
        ->assertSee('<div data-tm-cremation-store="riverside"></div>')
        ->assertSee('<script src="'.url('embed.js').'" async></script>');
});

test('an admin can edit a store and add a staff login', function () {
    $store = Store::factory()->create();

    $component = Livewire::test('pages::admin.stores.show', ['store' => $store->id]);
    $component->set('contactPhone', '555-000-1111');
    $component->call('save');
    $component->assertHasNoErrors();

    expect($store->fresh()->contact_phone)->toBe('555-000-1111');

    $component->set('staffName', 'Jordan Lee');
    $component->set('staffEmail', 'jordan@example.com');
    $component->call('createStaffUser');
    $component->assertHasNoErrors();

    expect($store->staff()->where('email', 'jordan@example.com')->exists())->toBeTrue();
});

test('an admin can create, edit, and remove products for a store', function () {
    $store = Store::factory()->create();

    $component = Livewire::test('pages::admin.stores.products', ['store' => $store->id]);
    $component->call('newProduct', ProductCategory::Urn->value);
    $component->set('formName', 'Marble Urn');
    $component->set('formPrice', '150.00');
    $component->call('saveProduct');
    $component->assertHasNoErrors();

    $product = $store->products()->where('name', 'Marble Urn')->first();
    expect($product)->not->toBeNull()
        ->and($product->price_cents)->toBe(15000)
        ->and($product->category)->toBe(ProductCategory::Urn);

    $component->call('editProduct', $product->id);
    $component->set('newVariantName', 'Large');
    $component->set('newVariantPrice', '25.00');
    $component->call('addVariant');

    expect($product->fresh()->variants()->count())->toBe(1);

    $component->call('deleteProduct', $product->id);
    expect($store->products()->whereKey($product->id)->exists())->toBeFalse();
});

test('a product cannot be edited through the wrong store\'s page', function () {
    $storeA = Store::factory()->create();
    $storeB = Store::factory()->create();
    $productInStoreB = Product::factory()->for($storeB)->create(['name' => 'Store B Heirloom Urn']);

    // Livewire's test harness renders ModelNotFoundException as a 404
    // response rather than rethrowing it, so assert on that response.
    Livewire::test('pages::admin.stores.products', ['store' => $storeA->id])
        ->call('editProduct', $productInStoreB->id)
        ->assertNotFound()
        ->assertDontSee('Store B Heirloom Urn');
});

test('a tampered product id cannot save over another store\'s product', function () {
    $storeA = Store::factory()->create();
    $storeB = Store::factory()->create();
    $productInStoreB = Product::factory()->for($storeB)->create(['name' => 'Original', 'price_cents' => 5000]);

    Livewire::test('pages::admin.stores.products', ['store' => $storeA->id])
        ->call('newProduct', ProductCategory::Urn->value)
        ->set('formName', 'Overwritten')
        ->set('formPrice', '1.00')
        ->set('editingProductId', $productInStoreB->id)
        ->call('saveProduct')
        ->assertNotFound();

    expect($productInStoreB->fresh())
        ->name->toBe('Original')
        ->price_cents->toBe(5000);
});

test('an order cannot be viewed via a mismatched store/order pair', function () {
    $storeA = Store::factory()->create();
    $storeB = Store::factory()->create();
    $orderInStoreB = Order::factory()->create([
        'store_id' => $storeB->id,
        'deceased_first_name' => 'Rosalind',
        'purchaser_email' => 'store-b-family@example.com',
    ]);

    Livewire::test('pages::admin.stores.order-detail', ['store' => $storeA->id, 'order' => $orderInStoreB->id])
        ->assertNotFound()
        ->assertDontSee('Rosalind')
        ->assertDontSee('store-b-family@example.com');
});

test('an admin can save a package with a taxable amount', function () {
    $store = Store::factory()->create();

    $component = Livewire::test('pages::admin.stores.products', ['store' => $store])
        ->set('formName', 'Simple Package')
        ->set('formCategory', ProductCategory::Package->value)
        ->set('formPrice', '2000.00')
        ->set('formTaxableAmount', '300.00')
        ->call('saveProduct');

    $component->assertHasNoErrors();

    $product = $store->products()->firstWhere('name', 'Simple Package');
    expect($product->price_cents)->toBe(200000)
        ->and($product->taxable_amount_cents)->toBe(30000)
        ->and($product->is_taxable)->toBeTrue();
});

test('a package taxable amount cannot exceed its price', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.products', ['store' => $store])
        ->set('formName', 'Simple Package')
        ->set('formCategory', ProductCategory::Package->value)
        ->set('formPrice', '100.00')
        ->set('formTaxableAmount', '150.00')
        ->call('saveProduct')
        ->assertHasErrors('formTaxableAmount');
});

test('an admin can set a store to a la carte', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store])
        ->set('checkoutPath', 'a_la_carte')
        ->call('save')
        ->assertHasNoErrors();

    expect($store->fresh()->isALaCarte())->toBeTrue();
});

test('stores are at-need unless an admin makes them pre-need', function () {
    $store = Store::factory()->create();

    expect($store->fresh()->isPreNeed())->toBeFalse();

    Livewire::test('pages::admin.stores.show', ['store' => $store])
        ->set('saleType', 'pre_need')
        ->call('save')
        ->assertHasNoErrors();

    expect($store->fresh()->isPreNeed())->toBeTrue();
});

test('an admin can enable a processing fee', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store])
        ->set('processingFeeEnabled', true)
        ->set('processingFeePercent', '3.50')
        ->call('save')
        ->assertHasNoErrors();

    expect($store->fresh())
        ->processing_fee_enabled->toBeTrue()
        ->processing_fee_bps->toBe(350);
});

test('a package saves its included items one per line', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.products', ['store' => $store])
        ->set('formName', 'Simple Package')
        ->set('formCategory', ProductCategory::Package->value)
        ->set('formPrice', '1000.00')
        ->set('formTaxableAmount', '0')
        ->set('formIncludedItems', "Basic container\n\n  Cremation permit  \nDeath certificates")
        ->call('saveProduct')
        ->assertHasNoErrors();

    expect($store->products()->first()->included_items)
        ->toBe(['Basic container', 'Cremation permit', 'Death certificates']);
});

test('an admin can save a required per-unit service', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.products', ['store' => $store])
        ->set('formName', 'Death certificates')
        ->set('formCategory', ProductCategory::Addon->value)
        ->set('formPrice', '250.00')
        ->set('formPerUnitPrice', '15.00')
        ->set('formPerUnitLabel', 'copy')
        ->set('formIsRequired', true)
        ->call('saveProduct')
        ->assertHasNoErrors();

    $product = $store->products()->first();

    expect($product->price_cents)->toBe(25000)
        ->and($product->per_unit_price_cents)->toBe(1500)
        ->and($product->per_unit_label)->toBe('copy')
        ->and($product->is_required)->toBeTrue();
});

test('packages cannot be pre-selected or priced per unit', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.products', ['store' => $store])
        ->set('formName', 'Simple Package')
        ->set('formCategory', ProductCategory::Package->value)
        ->set('formPrice', '1000.00')
        ->set('formTaxableAmount', '0')
        ->set('formPerUnitPrice', '15.00')
        ->set('formIsRequired', true)
        ->call('saveProduct')
        ->assertHasNoErrors();

    $product = $store->products()->first();

    expect($product->is_required)->toBeFalse()
        ->and($product->per_unit_price_cents)->toBeNull();
});

test('an admin can upload a general price list PDF and replace it', function () {
    Storage::fake('public');
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store])
        ->set('generalPriceListFile', UploadedFile::fake()->create('gpl.pdf', 100, 'application/pdf'))
        ->call('save')
        ->assertHasNoErrors();

    $firstPath = $store->fresh()->general_price_list_path;
    Storage::disk('public')->assertExists($firstPath);

    Livewire::test('pages::admin.stores.show', ['store' => $store->fresh()])
        ->set('generalPriceListFile', UploadedFile::fake()->create('new.pdf', 100, 'application/pdf'))
        ->call('save');

    Storage::disk('public')->assertMissing($firstPath);
    Storage::disk('public')->assertExists($store->fresh()->general_price_list_path);
});

test('the general price list must be a PDF', function () {
    Storage::fake('public');
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store])
        ->set('generalPriceListFile', UploadedFile::fake()->image('gpl.png'))
        ->call('save')
        ->assertHasErrors('generalPriceListFile');

    expect($store->fresh()->general_price_list_path)->toBeNull();
});

test('an admin can remove the general price list', function () {
    Storage::fake('public');
    Storage::disk('public')->put('price-lists/old.pdf', 'pdf');
    $store = Store::factory()->create(['general_price_list_path' => 'price-lists/old.pdf']);

    Livewire::test('pages::admin.stores.show', ['store' => $store])
        ->set('removeGeneralPriceList', true)
        ->call('save');

    expect($store->fresh()->general_price_list_path)->toBeNull();
    Storage::disk('public')->assertMissing('price-lists/old.pdf');
});

test('an admin can upload a logo and replace it', function () {
    Storage::fake('public');
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store])
        ->set('brandLogoFile', UploadedFile::fake()->image('logo.png', 600, 150))
        ->call('save')
        ->assertHasNoErrors();

    $firstPath = $store->fresh()->brand_logo_path;
    Storage::disk('public')->assertExists($firstPath);

    Livewire::test('pages::admin.stores.show', ['store' => $store->fresh()])
        ->set('brandLogoFile', UploadedFile::fake()->image('new.webp'))
        ->call('save');

    Storage::disk('public')->assertMissing($firstPath);
    Storage::disk('public')->assertExists($store->fresh()->brand_logo_path);
});

test('the logo must be a raster image', function (string $filename, string $mimeType) {
    Storage::fake('public');
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store])
        ->set('brandLogoFile', UploadedFile::fake()->create($filename, 10, $mimeType))
        ->call('save')
        ->assertHasErrors('brandLogoFile');

    expect($store->fresh()->brand_logo_path)->toBeNull();
})->with([
    'svg' => ['logo.svg', 'image/svg+xml'],
    'pdf' => ['logo.pdf', 'application/pdf'],
]);

test('an admin can remove the logo', function () {
    Storage::fake('public');
    Storage::disk('public')->put('logos/old.png', 'png');
    $store = Store::factory()->create(['brand_logo_path' => 'logos/old.png']);

    Livewire::test('pages::admin.stores.show', ['store' => $store])
        ->set('removeBrandLogo', true)
        ->call('save');

    expect($store->fresh()->brand_logo_path)->toBeNull();
    Storage::disk('public')->assertMissing('logos/old.png');
});

test('an admin can create an owner login, who can manage billing', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store])
        ->set('staffName', 'Morgan Lee')
        ->set('staffEmail', 'morgan@example.com')
        ->set('staffRole', StoreUserRole::Owner->value)
        ->call('createStaffUser')
        ->assertHasNoErrors();

    expect($store->staff()->where('email', 'morgan@example.com')->first()->isOwnerOf($store))->toBeTrue();
});

test('an admin can add and edit an option description on a choose-one item', function () {
    $store = Store::factory()->create();
    $handling = Product::factory()->for($store)->category(ProductCategory::Choice)->create(['price_cents' => 0]);

    $component = Livewire::test('pages::admin.stores.products', ['store' => $store->id])
        ->call('editProduct', $handling->id)
        ->set('newVariantName', 'Package and ship')
        ->set('newVariantPrice', '75.00')
        ->set('newVariantDescription', 'Sent by USPS Priority Mail Express.')
        ->call('addVariant')
        ->assertHasNoErrors();

    $option = $handling->variants()->first();
    expect($option->description)->toBe('Sent by USPS Priority Mail Express.');

    $component->call('editVariant', $option->id)
        ->assertSet('newVariantName', 'Package and ship')
        ->set('newVariantDescription', '')
        ->call('addVariant');

    expect($handling->variants()->count())->toBe(1)
        ->and($option->fresh()->description)->toBeNull()
        ->and($option->fresh()->price_delta_cents)->toBe(7500);
});

test('an admin can pre-select one option on a choose-one item', function () {
    $store = Store::factory()->create();
    $handling = Product::factory()->for($store)->category(ProductCategory::Choice)->create(['price_cents' => 0]);
    $pickUp = ProductVariant::factory()->for($handling)->default()->create(['name' => 'Pick up']);
    $ship = ProductVariant::factory()->for($handling)->create(['name' => 'Ship']);

    Livewire::test('pages::admin.stores.products', ['store' => $store->id])
        ->call('editProduct', $handling->id)
        ->call('editVariant', $ship->id)
        ->set('newVariantIsDefault', true)
        ->call('addVariant')
        ->assertHasNoErrors();

    expect($ship->fresh()->is_default)->toBeTrue()
        ->and($pickUp->fresh()->is_default)->toBeFalse();
});

test('an admin can point a store at its own vital statistics form', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store])
        ->set('vitalStatisticsUrl', 'not a link')
        ->call('save')
        ->assertHasErrors('vitalStatisticsUrl')
        ->set('vitalStatisticsUrl', 'https://riverside.example/vital-statistics')
        ->call('save')
        ->assertHasNoErrors();

    expect($store->fresh()->vital_statistics_url)->toBe('https://riverside.example/vital-statistics');
});

test('an admin can set the funeral home website', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store])
        ->set('websiteUrl', 'riverside')
        ->call('save')
        ->assertHasErrors('websiteUrl')
        ->set('websiteUrl', 'https://riverside.example')
        ->call('save')
        ->assertHasNoErrors();

    expect($store->fresh()->website_url)->toBe('https://riverside.example');
});

test('an admin can add an urn vault, listed between urns and add-ons', function () {
    $store = Store::factory()->create();

    $component = Livewire::test('pages::admin.stores.products', ['store' => $store->id])
        ->call('newProduct', ProductCategory::UrnVault->value)
        ->set('formName', 'No Burial')
        ->set('formPrice', '0.00')
        ->call('saveProduct');

    $component->assertHasNoErrors()->assertSeeInOrder(['Urns', 'Urn Vaults', 'Add-ons & Services']);
    expect($store->products()->sole()->only(['name', 'category', 'price_cents']))
        ->toBe(['name' => 'No Burial', 'category' => ProductCategory::UrnVault, 'price_cents' => 0]);
});

test('an admin can require an urn vault selection for a store', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->assertSet('requiresUrnVault', false)
        ->set('requiresUrnVault', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($store->fresh()->requires_urn_vault)->toBeTrue();
});

test('an admin can choose which categories pre-select their first item', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->set('preselectContainer', true)
        ->set('preselectUrnVault', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($store->fresh()->only(['preselect_container', 'preselect_urn', 'preselect_urn_vault']))
        ->toBe(['preselect_container' => true, 'preselect_urn' => false, 'preselect_urn_vault' => true]);
});

test('turning the family provided options on and off adds and hides their products', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->set('offersFamilyProvidedUrn', true)
        ->call('save')
        ->assertHasNoErrors();

    $urn = $store->products()->where('is_family_provided', true)->sole();

    expect($urn->category)->toBe(ProductCategory::Urn)
        ->and($urn->name)->toBe('Family Provided Urn')
        ->and($urn->price_cents)->toBe(0)
        ->and($urn->is_active)->toBeTrue();

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->assertSet('offersFamilyProvidedUrn', true)
        ->set('offersFamilyProvidedUrn', false)
        ->set('offersFamilyProvidedContainer', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($urn->fresh()->is_active)->toBeFalse()
        ->and($store->products()->where('is_family_provided', true)->where('category', ProductCategory::Container)->sole()->name)
        ->toBe('Family Provided Cremation Container');

    Livewire::test('pages::admin.stores.products', ['store' => $store])
        ->assertDontSee('Family Provided Cremation Container');
});

test('an admin can charge for the family provided urn', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->set('offersFamilyProvidedUrn', true)
        ->set('chargesForFamilyProvidedUrn', true)
        ->set('familyProvidedUrnPrice', '125.50')
        ->call('save')
        ->assertHasNoErrors();

    $urn = $store->products()->where('is_family_provided', true)->sole();

    expect($store->fresh()->only(['charges_for_family_provided_urn', 'family_provided_urn_price_cents']))
        ->toBe(['charges_for_family_provided_urn' => true, 'family_provided_urn_price_cents' => 12550])
        ->and($urn->price_cents)->toBe(12550)
        ->and($urn->description)->toContain('The charge is for the processing, placement, and care of the cremated remains into the urn.');

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->assertSet('familyProvidedUrnPrice', '125.50')
        ->set('chargesForFamilyProvidedUrn', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($urn->fresh()->price_cents)->toBe(0)
        ->and($urn->fresh()->description)->not->toContain('The charge is for');
});

test('an admin can show the family provided urn 6th', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->set('offersFamilyProvidedUrn', true)
        ->set('showsFamilyProvidedUrnSixth', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($store->fresh()->shows_family_provided_urn_sixth)->toBeTrue();

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->assertSet('showsFamilyProvidedUrnSixth', true);
});

test('a store can be set to suggest package savings to families', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->set('suggestsPackageSavings', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($store->fresh()->suggests_package_savings)->toBeTrue();
});

test('a pre-need store can offer away from home protection at a set price', function () {
    $store = Store::factory()->create(['sale_type' => 'pre_need']);

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->set('offersAwayFromHomeProtection', true)
        ->set('awayFromHomeProtectionPrice', '395.00')
        ->set('preselectAwayFromHomeProtection', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($store->fresh()->preselect_away_from_home_protection)->toBeTrue();

    $protection = $store->products()->where('is_away_from_home_protection', true)->sole();

    expect($protection->category)->toBe(ProductCategory::Addon)
        ->and($protection->name)->toBe('Away from Home Protection')
        ->and($protection->price_cents)->toBe(39500)
        ->and($protection->is_taxable)->toBeFalse()
        ->and($protection->is_active)->toBeTrue();

    $productsPage = Livewire::test('pages::admin.stores.products', ['store' => $store]);
    expect($productsPage->instance()->products()[ProductCategory::Addon->value])->toBeEmpty();

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->assertSet('awayFromHomeProtectionPrice', '395.00')
        ->set('offersAwayFromHomeProtection', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($protection->fresh()->is_active)->toBeFalse();
});

test('away from home protection is only offered by pre-need stores', function () {
    $store = Store::factory()->create(['sale_type' => 'pre_need']);

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->assertSee('Offer Away from Home Protection')
        ->set('offersAwayFromHomeProtection', true)
        ->set('awayFromHomeProtectionPrice', '')
        ->call('save')
        ->assertHasErrors(['awayFromHomeProtectionPrice' => 'required'])
        ->set('awayFromHomeProtectionPrice', '395.00')
        ->call('save')
        ->set('saleType', 'at_need')
        ->assertDontSee('Offer Away from Home Protection')
        ->call('save')
        ->assertHasNoErrors();

    expect($store->products()->where('is_away_from_home_protection', true)->sole()->is_active)->toBeFalse();
});

test('charging for the family provided urn needs a price', function () {
    $store = Store::factory()->create();

    Livewire::test('pages::admin.stores.show', ['store' => $store->id])
        ->set('offersFamilyProvidedUrn', true)
        ->set('chargesForFamilyProvidedUrn', true)
        ->set('familyProvidedUrnPrice', '')
        ->call('save')
        ->assertHasErrors(['familyProvidedUrnPrice' => 'required']);

    expect($store->fresh()->charges_for_family_provided_urn)->toBeFalse();
});
