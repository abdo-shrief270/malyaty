<?php

namespace App\Modules\Assistant\Actions;

use App\Modules\Assistant\Models\ProposedAction;
use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\Members;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\Toolbox;
use App\Modules\Assistant\Support\ToolInput;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Support\CapabilitiesCache;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * The member approves a card, and only now it happens: exactly what the card says or nothing. The module that does it writes
 * the activity log as for anything the member does, and a line that only they can read says that it came from a chat.
 */
final class ConfirmAction
{
    public function __construct(
        private readonly Toolbox $tools,
        private readonly Members $members,
        private readonly ActivityLogger $activity,
        private readonly CapabilitiesCache $capabilities,
    ) {}

    /** @param  int  $revision  of the card they saw */
    public function handle(User $user, string $actionId, int $revision): ProposedAction
    {
        $changed = null;
        DB::beginTransaction();
        try {
            // A second tap waits here and finds it done.
            $action = ProposedAction::query()->of($user->id)->lockForUpdate()->findOrFail($actionId);
            if ($action->status === ProposedAction::DONE) {
                DB::rollBack();

                return $action;
            }
            $tool = $this->tools->writer($action->tool);
            if ($action->status !== ProposedAction::PROPOSED || $tool === null) {
                throw ApiException::conflict('assistant_action_closed', (string) __('assistant::errors.assistant_action_closed'));
            }
            if ($action->revision !== $revision) {
                // It was shown again since, perhaps on another device.
                throw self::changed();
            }

            $card = $tool->perform(new ToolInput($action->input), InnerApi::for($user, $this->members->workspace()));
            if ($card->says($action->card())) {
                $action->update(['status' => ProposedAction::DONE, 'card' => $card->toArray(), 'decided_at' => now()]);
                $this->activity->record('assistant.action_done', $action, ['tool' => $action->tool]);
                DB::commit();
                // Its own reset may have come before this commit.
                $this->capabilities->forgetWorkspace($action->workspace_id);

                return $action;
            }
            $changed = $card;
            DB::rollBack();
        } catch (Refusal $e) {
            DB::rollBack();
            $this->refuse($user, $actionId, $e);
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $this->showAgain($user, $actionId, $revision, $changed);
    }

    /** The API does not take it any more. Something that may pass leaves the card open. */
    private function refuse(User $user, string $actionId, Refusal $refusal): never
    {
        if ($refusal->status >= 500 || $refusal->status === 429) {
            throw ApiException::make(503, 'service_unavailable', $refusal->getMessage());
        }
        ProposedAction::query()->of($user->id)->whereKey($actionId)->where('status', ProposedAction::PROPOSED)
            ->update(['status' => ProposedAction::FAILED, 'error' => mb_substr($refusal->toPeople(), 0, 500), 'decided_at' => now()]);

        throw ApiException::conflict('assistant_action_failed', $refusal->toPeople());
    }

    /** Something else changed since the card was made. They approve what they see, so they see it first. */
    private function showAgain(User $user, string $actionId, int $revision, Card $card): never
    {
        // Of two taps at once, one.
        ProposedAction::query()->of($user->id)->whereKey($actionId)->where('status', ProposedAction::PROPOSED)->where('revision', $revision)
            ->update(['card' => json_encode($card->toArray()), 'revision' => $revision + 1]);

        throw self::changed();
    }

    private static function changed(): ApiException
    {
        return ApiException::conflict('assistant_action_changed', (string) __('assistant::errors.assistant_action_changed'));
    }
}
