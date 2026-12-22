<?php

namespace App\Modules\Admin\Support;

/** Search terms for `ilike`, with the characters that mean something to it taken literally. */
final class Like
{
    public static function contains(string $term): string
    {
        return '%'.addcslashes($term, '\\%_').'%';
    }
}
