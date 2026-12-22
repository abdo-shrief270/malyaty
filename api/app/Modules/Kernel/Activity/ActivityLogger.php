<?php

namespace App\Modules\Kernel\Activity;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * The activity log writer. Every mutating Action records what it did here (CLAUDE.md rule 4):
 *
 *     $this->activity->record('account.updated', $account, ActivityLogger::changes($account));
 *
 * Actions are named `<subject>.<verb in the past tense>`. The row belongs to the bound workspace; call it before
 * the model's changes are saved if you want `changes()` to see them, or pass your own array.
 */
final class ActivityLogger
{
    /** Never written to the log, whatever the model says. */
    private const array SECRET = ['password', 'remember_token', 'secret', 'token', 'invite_token', 'two_factor_secret', 'two_factor_recovery_codes'];

    public function __construct(
        private readonly WorkspaceContext $workspace,
        private readonly Auth $auth,
        private readonly Request $request,
    ) {}

    /**
     * @param  array<string, mixed>  $changes
     */
    public function record(string $action, Model $subject, array $changes = [], ?string $userId = null): ActivityLog
    {
        $this->workspace->requireId('Writing the activity log');

        $user = $userId ?? $this->workspace->userId() ?? $this->auth->guard()->id();

        return ActivityLog::query()->create([
            'user_id' => $user === null ? null : (string) $user,
            'action' => $action,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => (string) $subject->getKey(),
            'changes' => $changes,
            'ip' => $this->request->ip(),
            'user_agent' => mb_substr((string) $this->request->userAgent(), 0, 500) ?: null,
        ]);
    }

    /**
     * The unsaved changes of a model as `{ attribute: { old, new } }`, without secrets and timestamps.
     *
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public static function changes(Model $model): array
    {
        $changes = [];
        foreach ($model->getDirty() as $attribute => $new) {
            if (in_array($attribute, [...self::SECRET, ...$model->getHidden(), 'created_at', 'updated_at'], true)) {
                continue;
            }
            $changes[$attribute] = ['old' => $model->getRawOriginal($attribute), 'new' => $new];
        }

        return $changes;
    }
}
