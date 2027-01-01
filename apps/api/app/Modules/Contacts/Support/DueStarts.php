<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Contacts\Models\Due;
use Closure;

/**
 * From which day a due was owed, when the module of its kind knows better than the day it was written down: money that was borrowed last week
 * and is entered today. The module says so in the `boot()` of its service provider:
 *
 *     $this->app->make(DueStarts::class)->register(Due::LOAN, Loans::daysOf(...));
 */
final class DueStarts
{
    /** @var array<string, Closure(string, list<string>): array<string, string>> by the kind of the due */
    private array $sources = [];

    /** @param  Closure(string, list<string>): array<string, string>  $days  the acting member and ids of dues; the day (Y-m-d) by id, of those whose money that member sees */
    public function register(string $kind, Closure $days): void
    {
        $this->sources[$kind] = $days;
    }

    /**
     * @param  iterable<Due>  $dues
     * @return array<string, string> by the id of the due, of those that are known
     */
    public function of(string $userId, iterable $dues): array
    {
        $ids = [];
        foreach ($dues as $due) {
            if (isset($this->sources[$due->kind])) {
                $ids[$due->kind][] = $due->id;
            }
        }
        $days = [];
        foreach ($ids as $kind => $of) {
            foreach (array_chunk($of, 5000) as $some) {
                $days += $this->sources[$kind]($userId, $some);
            }
        }

        return $days;
    }
}
