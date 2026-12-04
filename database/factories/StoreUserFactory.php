<?php

namespace Database\Factories;

use App\Enums\StoreUserRole;
use App\Models\Store;
use App\Models\StoreUser;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StoreUser>
 */
class StoreUserFactory extends Factory
{
    protected $model = StoreUser::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->name(),
            'email' => $this->faker->unique()->safeEmail(),
            'invitation_accepted_at' => now(),
        ];
    }

    /**
     * Give the login access to a store (as its owner unless told otherwise).
     * Chain it again for each extra location.
     */
    public function forStore(Store $store, StoreUserRole $role = StoreUserRole::Owner): static
    {
        return $this->hasAttached($store, ['role' => $role->value], 'stores');
    }

    /**
     * Invited by email but has not signed in through WorkOS yet.
     */
    public function invited(): static
    {
        return $this->state([
            'invited_at' => now(),
            'invitation_accepted_at' => null,
        ]);
    }
}
