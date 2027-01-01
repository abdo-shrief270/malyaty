<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Contacts\Models\Due;
use Closure;

/**
 * Whether the money a due is about moved in somebody's private account. The due is everybody's, and then the activity log
 * does not say who changes, cancels or deletes it, because that is most likely the one whose account it is. The module of a
 * kind says so in the `boot()` of its service provider:
 *
 *     $this->app->make(PrivateMoney::class)->register(Due::LOAN, fn (Due $due): bool => Loans::isPrivate($due->id));
 */
final class PrivateMoney
{
    /** @var array<string, Closure(Due): bool> by the kind of the due */
    private array $checks = [];

    /** @param  Closure(Due): bool  $check  asked while the due is locked, so it locks nothing */
    public function register(string $kind, Closure $check): void
    {
        $this->checks[$kind] = $check;
    }

    public function isBehind(Due $due): bool
    {
        return isset($this->checks[$due->kind]) && $this->checks[$due->kind]($due);
    }
}
