<?php

namespace App\Modules\Reports\Files;

use App\Modules\Kernel\Money\Money;

/**
 * A report as a file has it, whatever the format, in the language of the file.
 *
 * @phpstan-type Cell string|int|Money|null
 */
final readonly class ReportTable
{
    /**
     * @param  list<array{string, string}>  $facts  what it is about, each with its name
     * @param  non-empty-list<Column>  $columns
     * @param  list<list<Cell>>  $rows
     * @param  list<Cell>|null  $total  a last line, whose first cell is a text
     * @param  list<array{string, Money}>  $handedOver  what was lent and borrowed, which is in none of the rows
     * @param  string|null  $note  something to know about the rows
     * @param  int|null  $bar  the column that the PDF draws a bar for
     */
    public function __construct(
        public string $title,
        public array $facts,
        public array $columns,
        public array $rows,
        public ?array $total = null,
        public array $handedOver = [],
        public ?string $note = null,
        public ?int $bar = null,
    ) {}
}
