<?php

namespace App\Modules\Tenancy\Support;

use Illuminate\Support\Str;

/**
 * The secret in an invitation link. Only its hash is stored (CLAUDE.md rule 12), so the link cannot be rebuilt
 * from the database.
 */
final class InviteToken
{
    public const int DAYS_VALID = 7;

    public static function generate(): string
    {
        return Str::random(48);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
