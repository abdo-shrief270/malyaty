<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Models\User;

final class RegisterUser
{
    public function __construct(private readonly SendEmailVerification $sendVerification) {}

    /**
     * @param  array{name: string, email: string, password: string, locale?: string|null, timezone?: string|null, display_currency?: string|null, phone?: string|null, referral_code?: string|null, terms_version?: string|null}  $data
     */
    public function handle(array $data): User
    {
        $user = new User([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'password' => $data['password'],
            'locale' => $data['locale'] ?? app()->getLocale(),
            'timezone' => $data['timezone'] ?? config('product.defaults.timezone'),
            'display_currency' => $data['display_currency'] ?? config('product.defaults.currency'),
            'referred_by_code' => $data['referral_code'] ?? null,
        ]);
        if (isset($data['terms_version'])) {
            $user->forceFill(['terms_version' => $data['terms_version'], 'terms_accepted_at' => now()]);
        }
        $user->save();

        $this->sendVerification->handle($user);

        return $user;
    }
}
