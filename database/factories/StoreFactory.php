<?php

namespace Database\Factories;

use App\Enums\StoreSaleType;
use App\Enums\StoreStatus;
use App\Enums\StripeMode;
use App\Models\Store;
use App\Models\StoreStripeAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Store>
 */
class StoreFactory extends Factory
{
    protected $model = Store::class;

    public function definition(): array
    {
        $name = $this->faker->company().' Cremation Care';

        return [
            'name' => $name,
            'slug' => str($name.'-'.$this->faker->unique()->numberBetween(1000, 9999))->slug(),
            'status' => StoreStatus::Active,
            'contact_name' => $this->faker->name(),
            'contact_email' => $this->faker->companyEmail(),
            'contact_phone' => $this->faker->numerify('###-###-####'),
            'general_email' => $this->faker->companyEmail(),
            'timezone' => 'America/New_York',
            'platform_fee_bps' => 500,
        ];
    }

    public function draft(): static
    {
        return $this->state(['status' => StoreStatus::Draft]);
    }

    public function requiresContainer(): static
    {
        return $this->state(['requires_container' => true]);
    }

    public function requiresUrn(): static
    {
        return $this->state(['requires_urn' => true]);
    }

    public function requiresUrnVault(): static
    {
        return $this->state(['requires_urn_vault' => true]);
    }

    public function chargesForFamilyProvidedUrn(int $priceCents = 15000): static
    {
        return $this->state([
            'offers_family_provided_urn' => true,
            'charges_for_family_provided_urn' => true,
            'family_provided_urn_price_cents' => $priceCents,
        ]);
    }

    public function offersAwayFromHomeProtection(int $priceCents = 39500): static
    {
        return $this->state([
            'sale_type' => StoreSaleType::PreNeed,
            'offers_away_from_home_protection' => true,
            'away_from_home_protection_price_cents' => $priceCents,
        ]);
    }

    /**
     * Taking payments in the given mode, through a Stripe account for it
     * that has finished onboarding.
     */
    public function stripeConnected(StripeMode $mode = StripeMode::Test): static
    {
        return $this->state(['stripe_mode' => $mode])
            ->has(StoreStripeAccount::factory()->state(['mode' => $mode]), 'stripeAccounts');
    }
}
