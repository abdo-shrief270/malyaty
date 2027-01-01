<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Http\Errors\ApiException;
use Closure;

/**
 * Who needs a due without an origin to stay, as TransactionHolds does for transactions. Such a due is deleted at `/dues`, and
 * what else belongs to it would be left behind. The module of its kind says so in the `boot()` of its service provider:
 *
 *     $this->app->make(DueHolds::class)->register('people_ledger', fn (array $dues): array => [$dues[0]->id => __('...')]);
 */
final class DueHolds
{
    /** @var array<string, Closure(list<Due>): array<string, string>> */
    private array $checks = [];

    /**
     * @param  string  $module  the key of the module that asks; registering again replaces its check
     * @param  Closure(list<Due>): array<string, string>  $holds  gets all dues of a page at once, and answers for those that stay,
     *                                                            by id, what to do instead. Everybody who sees the due may read
     *                                                            it. Asked again while a due is locked, so it locks nothing
     */
    public function register(string $module, Closure $holds): void
    {
        $this->checks[$module] = $holds;
    }

    /**
     * What holds each of these, for `can`. A list calls it once for its page.
     *
     * @param  iterable<Due>  $dues
     */
    public function load(iterable $dues): void
    {
        $dues = [...$dues];
        $found = [];
        foreach ($dues === [] ? [] : $this->checks as $module => $holds) {
            foreach ($holds(array_values($dues)) as $id => $message) {
                $found[$id][$module] = $message;
            }
        }
        foreach ($dues as $due) {
            $due->rememberHolds($found[$due->id] ?? []);
        }
    }

    /** @throws ApiException `409 due_in_use` */
    public function ensureFree(Due $due): void
    {
        $this->load([$due]);
        foreach ($due->holds() as $module => $message) {
            throw ApiException::conflict('due_in_use', $message, ['module' => $module]);
        }
    }
}
