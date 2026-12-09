<?php

namespace Database\Factories;

use App\Enums\StripeMode;
use App\Models\Store;
use App\Models\StoreStripeAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StoreStripeAccount>
 */
class StoreStripeAccountFactory extends Factory
{
    /**
     * A test-mode account that has finished onboarding and can take payments.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'store_id' => Store::factory(),
            'mode' => StripeMode::Test,
            'stripe_account_id' => 'acct_'.$this->faker->unique()->bothify('##########'),
            'stripe_details_submitted' => true,
            'stripe_charges_enabled' => true,
            'stripe_payouts_enabled' => true,
        ];
    }

    public function live(): static
    {
        return $this->state(['mode' => StripeMode::Live]);
    }

    /**
     * Created in Stripe, but onboarding hasn't been finished.
     */
    public function unfinished(): static
    {
        return $this->state([
            'stripe_details_submitted' => false,
            'stripe_charges_enabled' => false,
            'stripe_payouts_enabled' => false,
        ]);
    }
}
