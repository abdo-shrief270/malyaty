<?php

namespace App\Modules\Kernel\Concerns;

use Illuminate\Database\Eloquent\Concerns\HasUlids;

/**
 * ULID primary key (docs/01-architecture.md §2). Ids are lowercase 26-character strings that sort by creation time.
 */
trait HasUlid
{
    use HasUlids;
}
