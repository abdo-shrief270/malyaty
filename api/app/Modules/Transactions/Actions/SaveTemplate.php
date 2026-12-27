<?php

namespace App\Modules\Transactions\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\TransactionTemplate;
use App\Modules\Transactions\Support\RowsMoved;
use App\Modules\Transactions\Support\TemplateReferences;
use LogicException;

/**
 * Makes or changes a template of the acting member. Whether they may is asked before (Policies\TransactionTemplatePolicy:
 * `update`, and `share` for `is_shared`).
 */
final class SaveTemplate
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly TemplateReferences $references,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  TransactionTemplate|null  $template  null for a new one, which needs `name` and `payload`
     * @param  array{name?: string, is_shared?: bool, is_favorite?: bool, sort?: int, payload?: array<string, mixed>}  $data
     */
    public function handle(?TransactionTemplate $template, array $data): TransactionTemplate
    {
        $userId = $this->context->userId() ?? throw new LogicException('A template needs an acting member.');

        // The accounts are held before the template, as whoever hides an account does it.
        return RowsMoved::retry(function () use ($template, $data, $userId): TransactionTemplate {
            $template = $template === null
                ? new TransactionTemplate(['user_id' => $userId, 'created_by' => $userId])
                : TransactionTemplate::query()->visibleTo($userId)->findOrFail($template->id);
            $before = $template->exists ? $template->payload : [];
            $payload = $data['payload'] ?? $before;
            $isShared = $data['is_shared'] ?? $template->user_id === null;

            if (isset($data['payload']) || ($isShared && $template->user_id !== null)) {
                $this->references->holdAccounts($payload, $isShared, $template->exists ? $template->accountIds() : []);
            }
            if ($template->exists) {
                $template = TransactionTemplate::query()->visibleTo($userId)->lockForUpdate()->findOrFail($template->id);
                if ($template->payload != $before) {
                    throw new RowsMoved;
                }
            }
            if (isset($data['payload'])) {
                $this->references->hold($payload, $before);
            }

            return $this->store($template, $data, $isShared, $userId);
        });
    }

    /**
     * @param  array{name?: string, is_shared?: bool, is_favorite?: bool, sort?: int, payload?: array<string, mixed>}  $data
     */
    private function store(TransactionTemplate $template, array $data, bool $isShared, string $userId): TransactionTemplate
    {
        $isNew = ! $template->exists;
        $turns = $isNew || $isShared !== ($template->user_id === null);
        if ($turns) {
            // Its place among somebody's own templates would tell the others how many there are.
            $data['sort'] ??= self::lastPosition($isShared ? null : $userId);
        }
        unset($data['is_shared']);

        // As for an account: what else changes is for the owner while it is still, or already, their own.
        if ($turns && ! $isShared) {
            $template->user_id = $userId;
        }
        $template->fill($data);
        if ($isNew) {
            $template->user_id = $isShared ? null : $userId;
            $template->save();
            $this->activity->record('transaction_template.created', $template, ['name' => $template->name, 'is_shared' => $isShared]);

            return $template;
        }
        if ($template->isDirty()) {
            $changes = ActivityLogger::changes($template);
            unset($changes['payload'], $changes['user_id']);
            if ($template->isDirty('payload')) {
                $changes['also_changed'] = ['payload'];
            }
            if ($changes !== []) {
                $this->activity->record('transaction_template.updated', $template, $changes);
            }
        }
        if ($turns) {
            $template->user_id = $isShared ? null : $userId;
            $this->activity->record('transaction_template.visibility_changed', $template, ['is_shared' => ['old' => ! $isShared, 'new' => $isShared]]);
        }
        $template->save();

        return $template;
    }

    /**
     * @param  string|null  $ownerId  null for a shared one, which goes after the shared ones only
     */
    private static function lastPosition(?string $ownerId): int
    {
        $templates = TransactionTemplate::query();
        $ownerId === null ? $templates->whereNull('user_id') : $templates->visibleTo($ownerId);

        return min((int) $templates->max('sort') + 1, TransactionTemplate::MAX_SORT);
    }
}
