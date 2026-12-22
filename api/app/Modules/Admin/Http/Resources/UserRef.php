<?php

namespace App\Modules\Admin\Http\Resources;

use App\Modules\Auth\Models\User;

/** The short form of a user inside another resource. */
final class UserRef
{
    /**
     * @return array{id: string, name: string, email: string}
     */
    public static function of(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];
    }
}
