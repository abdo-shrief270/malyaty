<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Transactions\Models\Transaction;
use Closure;
use Illuminate\Contracts\Container\Container;

/**
 * The one place where a module can turn a transaction that would be posted into a pending one:
 *
 *     $this->app->make(PostingRules::class)->register('approvals', ApprovalRule::class);
 *
 * Whoever records or posts, over the API or from a job, passes here. The module itself posts what it has let through with
 * `PostTransaction::handle($transaction, by: 'approvals')`, and changes a posted one with
 * `UpdateTransaction::handle($transaction, $data, by: 'approvals')`: its own rule is not asked then.
 *
 * There is no rule in this package. A rule decides about `posted`; to keep others from changing or voiding a transaction
 * meanwhile, register a TransactionHold too.
 */
final class PostingRules
{
    /** @var array<string, class-string<PostingRule>> */
    private array $rules = [];

    public function __construct(private readonly Container $app) {}

    /**
     * @param  class-string<PostingRule>  $rule
     */
    public function register(string $module, string $rule): void
    {
        $this->rules[$module] = $rule;
    }

    /**
     * Asks every rule about the sides of one entry.
     *
     * @param  list<Transaction>  $sides
     * @return list<Closure(): void> what to call once they are stored as pending; empty when nothing holds them back
     */
    public function holdingBack(array $sides, ?string $by = null): array
    {
        $tell = [];
        foreach ($this->rules as $module => $class) {
            $rule = $module === $by ? null : $this->app->make($class);
            foreach ($rule === null ? [] : $sides as $side) {
                if ($rule->holdsBack($side)) {
                    $tell[] = fn () => $rule->heldBack($side);
                }
            }
        }

        return $tell;
    }
}
