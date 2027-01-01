<?php

namespace App\Modules\Forecast\Contributors;

use App\Modules\Contacts\Support\UpcomingDues;
use App\Modules\Forecast\Contracts\ForecastContributor;
use App\Modules\Forecast\Support\Movement;
use App\Modules\Forecast\Support\Window;

/** The dues with a day, both ways, without the part a payment waits for: that is a transaction with a day of its own. */
final class DuesContributor implements ForecastContributor
{
    public function __construct(private readonly UpcomingDues $dues) {}

    public function permission(): string
    {
        return 'dues.view';
    }

    public function movements(Window $window): iterable
    {
        foreach ($this->dues->between(null, $window->until) as $due) {
            yield new Movement(
                plannedOn: $due->on,
                amount: $due->amount,
                group: Movement::DUES,
                kind: $due->kind,
                record: ['due', $due->dueId],
                title: $due->title,
                contactId: $due->contactId,
                contactName: $due->contactName,
            );
        }
    }
}
