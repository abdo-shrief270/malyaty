<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Contacts\Support\SearchText;

/** The words of a transaction as they are searched, folded in the one way of the app (SearchText of Contacts). */
final class SearchKey
{
    /**
     * @param  list<string|null>  $notes  of the lines
     */
    public static function of(?string $description, array $notes): string
    {
        // A line each, so a search does not run from one into the next.
        return implode("\n", array_filter(array_map(fn (?string $text) => SearchText::key((string) $text), [$description, ...$notes]), fn (string $key) => $key !== ''));
    }

    /** The LIKE pattern for a text somebody searches, its own wildcards taken literally. */
    public static function pattern(string $text): string
    {
        return '%'.addcslashes(SearchText::key($text), '\\%_').'%';
    }
}
