<?php

namespace App\Modules\Reports\Files;

final readonly class Column
{
    public function __construct(public string $name, public Kind $kind) {}
}
