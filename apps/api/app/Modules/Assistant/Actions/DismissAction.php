<?php

namespace App\Modules\Assistant\Actions;

use App\Modules\Assistant\Models\ProposedAction;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;

/** The member does not want it. Nothing had happened, so there is nothing to log. */
final class DismissAction
{
    public function handle(string $userId, string $actionId): ProposedAction
    {
        return DB::transaction(function () use ($userId, $actionId): ProposedAction {
            $action = ProposedAction::query()->of($userId)->lockForUpdate()->findOrFail($actionId);
            if ($action->status === ProposedAction::DONE) {
                throw ApiException::conflict('assistant_action_closed', (string) __('assistant::errors.assistant_action_closed'));
            }
            if ($action->status === ProposedAction::PROPOSED) {
                $action->update(['status' => ProposedAction::DISMISSED, 'decided_at' => now()]);
            }

            return $action;
        });
    }
}
