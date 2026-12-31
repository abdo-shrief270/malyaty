<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Categories\Actions\EnsureSystemCategory;
use App\Modules\Contacts\Models\Due;

/**
 * The category a payment gets when nobody chose one, by the kind of the due it pays. The module of a kind says so in the
 * `boot()` of its service provider, for money that is not income or spending when it comes back:
 *
 *     $this->app->make(PaymentCategories::class)->register(Due::LOAN, Due::RECEIVABLE, 'loan_repaid_to_me');
 */
final class PaymentCategories
{
    /** @var array<string, string> keys of system categories */
    private array $keys = [];

    public function __construct(private readonly EnsureSystemCategory $systemCategory) {}

    /** @param  string  $key  a system category, of the kind `income` for a receivable and `expense` for a payable */
    public function register(string $kind, string $direction, string $key): void
    {
        $this->keys["{$kind}.{$direction}"] = $key;
    }

    /**
     * Before any account or transaction is locked, and before the database transaction where there is none yet: the category
     * may have to be made, and that waits for whoever changes the categories.
     */
    public function idFor(Due $due): ?string
    {
        $key = $this->keyFor($due);

        return $key === null ? null : $this->systemCategory->handle($key)->id;
    }

    /** The key of that system category. It asks nothing and makes nothing. */
    public function keyFor(Due $due): ?string
    {
        return $this->keys["{$due->kind}.{$due->direction}"] ?? null;
    }
}
