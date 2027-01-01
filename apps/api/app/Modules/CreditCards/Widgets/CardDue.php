<?php

namespace App\Modules\CreditCards\Widgets;

use App\Modules\CreditCards\Http\Resources\CardResource;
use App\Modules\CreditCards\Support\Cards;
use App\Modules\CreditCards\Support\CardState;
use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

/** `CardDueWidget` in the contract. */
final class CardDue implements WidgetSource
{
    private const int SHOWN = 3;

    public function __construct(private readonly WorkspaceContext $context, private readonly Cards $cards) {}

    public function data(): mixed
    {
        $due = array_values(array_filter($this->cards->visibleTo((string) $this->context->userId()), fn (CardState $card): bool => $card->toPay() !== null));
        usort($due, fn (CardState $a, CardState $b): int => $a->toPay()?->statement->due_on <=> $b->toPay()?->statement->due_on);

        return ['cards' => CardResource::collection(array_slice($due, 0, self::SHOWN)), 'count' => count($due)];
    }
}
