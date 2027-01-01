<?php

namespace App\Modules\Forecast\Http\Resources;

use App\Modules\Forecast\Support\Movement;
use App\Modules\Forecast\Support\Outlook;

/** `ForecastMovement` in the contract. */
final class MovementResource
{
    /**
     * @return array<string, mixed>
     */
    public static function of(Movement $movement, Outlook $outlook): array
    {
        return [
            'on' => $movement->on($outlook->today),
            'planned_on' => $movement->plannedOn,
            'direction' => $movement->comesIn() ? 'in' : 'out',
            'amount' => $movement->amount->absolute(),
            'worth' => $movement->worth === null ? null : $outlook->money(abs($movement->worth)),
            'group' => $movement->group,
            'kind' => $movement->kind,
            'title' => $movement->title,
            'contact' => $movement->contactId === null ? null : ['id' => $movement->contactId, 'name' => (string) $movement->contactName],
            'account_id' => $movement->accountId,
            'record' => ['type' => $movement->record[0], 'id' => $movement->record[1]],
            'scheduled_item_id' => $movement->itemId,
            'is_estimate' => $movement->isEstimate,
            'counts' => $movement->counts,
        ];
    }
}
