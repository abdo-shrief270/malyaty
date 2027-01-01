<?php

namespace App\Modules\Zakat\Support;

use App\Modules\Kernel\Money\Money;

/** A line of the estimate: the things of one kind together. */
final readonly class Group
{
    /**
     * @param  list<Item>  $items  the largest first
     */
    public function __construct(public string $kind, public Money $amount, public array $items) {}

    /**
     * Those that count and have an amount, the largest line first.
     *
     * @param  list<Item>  $items
     * @return list<self>
     */
    public static function of(array $items): array
    {
        $groups = [];
        foreach ($items as $item) {
            if ($item->counts && $item->amount !== null) {
                $groups[$item->group][] = $item;
            }
        }
        $lines = [];
        foreach ($groups as $kind => $of) {
            usort($of, fn (Item $a, Item $b): int => [$b->amount?->amount, $a->id] <=> [$a->amount?->amount, $b->id]);
            $sum = array_reduce($of, fn (?Money $sum, Item $item): ?Money => $sum === null || $item->amount === null ? $item->amount : $sum->plus($item->amount));
            if ($sum !== null) {
                $lines[] = new self($kind, $sum, $of);
            }
        }
        usort($lines, fn (self $a, self $b): int => [$b->amount->amount, $a->kind] <=> [$a->amount->amount, $b->kind]);

        return $lines;
    }
}
