<?php

namespace App\Modules\Kernel\Activity;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The activity log writer. Every mutating Action records what it did here (CLAUDE.md rule 4):
 *
 *     $this->activity->record('account.updated', $account, ActivityLogger::changes($account));
 *
 * Actions are named `<subject>.<verb in the past tense>`. The row belongs to the bound workspace; call it before
 * the model's changes are saved if you want `changes()` to see them, or pass your own array.
 *
 * What a super-admin does while acting as a user is that user's entry with a marker of who really acted
 * (ImpersonationContext), in the jobs of such a request too.
 */
final class ActivityLogger
{
    /** An attribute with one of these in its name is never written to the log, whatever the model says. */
    private const array SECRET = ['password', 'secret', 'token', 'recovery_codes'];

    public function __construct(
        private readonly WorkspaceContext $workspace,
        private readonly Auth $auth,
        private readonly Request $request,
        private readonly ImpersonationContext $impersonation,
    ) {}

    /**
     * @param  array<string, mixed>  $changes
     * @param  bool  $withoutActor  says what happened and not who did it: no user, address or device. For an entry about a
     *                              shared row that everybody reads, where who acted would give away something private. What
     *                              support did is still marked as such
     */
    public function record(string $action, Model $subject, array $changes = [], ?string $userId = null, bool $withoutActor = false): ActivityLog
    {
        $this->workspace->requireId('Writing the activity log');

        $user = $withoutActor ? null : $userId ?? $this->workspace->userId() ?? $this->auth->guard()->id();

        return ActivityLog::query()->create([
            'user_id' => $user === null ? null : (string) $user,
            'impersonated_by' => $this->impersonation->impersonatorId(),
            'impersonation_id' => $this->impersonation->impersonationId(),
            'action' => $action,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => (string) $subject->getKey(),
            'changes' => $changes,
            'private_to' => $this->privateTo($subject),
            'ip' => $withoutActor ? null : $this->request->ip(),
            'user_agent' => $withoutActor ? null : (mb_substr((string) $this->request->userAgent(), 0, 500) ?: null),
        ]);
    }

    /** The owner of a private row. What happens to it is nobody else's to read, in the log either. */
    private function privateTo(Model $subject): ?string
    {
        if (! method_exists($subject, 'isPrivate') || ! $subject->isPrivate()) {
            return null;
        }

        $owner = $subject->getAttribute('owner_user_id');

        // A private row without an owner stays private: the entry is then for nobody.
        return is_string($owner) && $owner !== '' ? $owner : ActivityLog::PRIVATE_TO_NOBODY;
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
            if (in_array($attribute, [...$model->getHidden(), 'created_at', 'updated_at'], true) || Str::contains($attribute, self::SECRET)) {
                continue;
            }
            $changes[$attribute] = ['old' => $model->getRawOriginal($attribute), 'new' => $new];
        }

        return $changes;
    }
}
