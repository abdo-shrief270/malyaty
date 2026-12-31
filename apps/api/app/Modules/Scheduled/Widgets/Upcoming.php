<?php

namespace App\Modules\Scheduled\Widgets;

use App\Modules\Dashboard\Support\WidgetSource;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Http\Resources\ScheduledOccurrenceResource;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Scheduled\Support\ScheduledBook;

/** `UpcomingWidget` in the contract: what is overdue, due and coming within a month. */
final class Upcoming implements WidgetSource
{
    private const int MONTHS = 1;

    private const int SHOWN = 5;

    public function __construct(private readonly WorkspaceContext $context, private readonly ScheduledBook $book) {}

    public function data(): mixed
    {
        $open = ScheduledOccurrence::query()->visibleTo((string) $this->context->userId())->expected()
            ->where('status', ScheduledOccurrence::OPEN)->where('due_on', '<=', $this->book->horizon(self::MONTHS));

        return [
            'occurrences' => ScheduledOccurrenceResource::collection(
                (clone $open)->with(ScheduledOccurrenceResource::RELATIONS)->orderBy('due_on')->orderBy('id')->limit(self::SHOWN)->get(),
            ),
            'count' => $open->count(),
        ];
    }
}
