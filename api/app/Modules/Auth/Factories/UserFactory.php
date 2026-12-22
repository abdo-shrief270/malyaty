<?php

namespace App\Modules\Auth\Factories;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\Totp;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    protected static ?string $password = null;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'locale' => 'en',
            'display_currency' => 'EGP',
            'timezone' => 'Africa/Cairo',
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn () => ['email_verified_at' => null]);
    }

    /** Two-factor authentication switched on, with a known secret and two recovery codes. */
    public function withTwoFactor(?string $secret = null): static
    {
        return $this->afterCreating(function (User $user) use ($secret): void {
            $user->forceFill([
                'two_factor_secret' => $secret ?? Totp::generateSecret(),
                'two_factor_recovery_codes' => ['recovery-one', 'recovery-two'],
                'two_factor_confirmed_at' => now(),
            ])->save();
        });
    }
}
