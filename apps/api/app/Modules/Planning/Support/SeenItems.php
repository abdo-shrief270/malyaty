<?php

namespace App\Modules\Planning\Support;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Models\ScheduledItem;

/** Which scheduled items the acting member sees, of those that changes name. */
final class SeenItems
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * @param  list<string>  $ids
     * @return array<string, string> the titles by id
     */
    public function titles(array $ids): array
    {
        if ($ids === [] || ! $this->context->can('scheduled.view')) {
            return [];
        }

        return ScheduledItem::query()->visibleTo((string) $this->context->userId())->whereIn('id', array_unique($ids))->pluck('title', 'id')->all();
    }
}
