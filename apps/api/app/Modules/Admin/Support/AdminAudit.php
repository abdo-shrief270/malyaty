<?php

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Models\Plan;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * The admin audit log writer. Every mutating Action of this module records what it did:
 *
 *     $this->audit->record($admin, 'workspace.plan_changed', $workspace, ['plan' => ['old' => 'free', 'new' => 'pro']]);
 *
 * Actions are named `<subject>.<verb in the past tense>` and have a sentence in `lang/<locale>/audit.php`. Without
 * an admin the change came from the console.
 */
final class AdminAudit
{
    public const string USER = 'user';

    public const string WORKSPACE = 'workspace';

    public const string PLAN = 'plan';

    public const string MODULE = 'module';

    public const string FEEDBACK = 'feedback';

    public const string ANNOUNCEMENT = 'announcement';

    public const array SUBJECTS = [self::USER, self::WORKSPACE, self::PLAN, self::MODULE, self::FEEDBACK, self::ANNOUNCEMENT];

    public function __construct(private readonly Request $request) {}

    /**
     * @param  array<string, mixed>  $changes  a summary of the change; never a secret
     * @param  bool  $fromRequest  false when nobody's browser asked for it (a scheduled job): no address is kept
     */
    public function record(?User $admin, string $action, User|Workspace|Plan|AuditSubject|null $subject = null, array $changes = [], bool $fromRequest = true): AdminAuditLog
    {
        $fromRequest = $fromRequest && $admin !== null;

        return AdminAuditLog::query()->create([
            'admin_id' => $admin?->id,
            'action' => $action,
            'subject_type' => match (true) {
                $subject instanceof AuditSubject => $subject->type,
                $subject instanceof User => self::USER,
                $subject instanceof Workspace => self::WORKSPACE,
                $subject instanceof Plan => self::PLAN,
                default => null,
            },
            'subject_id' => match (true) {
                $subject === null => null,
                $subject instanceof AuditSubject => $subject->id,
                default => (string) $subject->getKey(),
            },
            'subject_label' => $subject === null ? null : self::label($subject),
            'changes' => $changes,
            'ip' => $fromRequest ? $this->request->ip() : null,
            'user_agent' => $fromRequest ? (mb_substr((string) $this->request->userAgent(), 0, 500) ?: null) : null,
        ]);
    }

    /** What the subject is called now, kept so the entry still reads after the subject is gone. */
    private static function label(Model|AuditSubject $subject): string
    {
        return mb_substr(match (true) {
            $subject instanceof AuditSubject => $subject->label,
            $subject instanceof User => $subject->email,
            $subject instanceof Workspace => $subject->name,
            $subject instanceof Plan => $subject->key,
            default => (string) $subject->getKey(),
        }, 0, 255);
    }
}
