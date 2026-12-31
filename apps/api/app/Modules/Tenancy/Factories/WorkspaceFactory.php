<?php

namespace App\Modules\Tenancy\Factories;

use App\Modules\Auth\Models\User;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A bare workspace row. Tests that need its owner as a member use Testing\Tenants::workspace() instead.
 *
 * @extends Factory<Workspace>
 */
final class WorkspaceFactory extends Factory
{
    protected $model = Workspace::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => 'personal',
            'persona' => 'essentials',
            'name' => fake()->company(),
            'owner_id' => User::factory(),
            'base_currency' => 'EGP',
            'country' => 'EG',
            'timezone' => 'Africa/Cairo',
            'locale' => 'en',
        ];
    }

    public function business(): static
    {
        return $this->state(fn () => ['type' => 'business', 'persona' => 'business']);
    }
}
