<?php

namespace App\Modules\AccountData\Actions;

use App\Modules\AccountData\Support\StoredFiles;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Removes a deleted account for good. What only the user could see goes. What they recorded for everybody in the workspaces
 * of others stays, and so does their row in `users`, because those records point at it; but it is nobody's any more: no
 * name, no address, nothing to sign in with.
 */
final class PurgeUser
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ErasePrivateAccounts $erasePrivateAccounts) {}

    /** @return bool false when it is not due (any more), or while a workspace of theirs is still there */
    public function handle(string $userId): bool
    {
        return $this->context->withoutTenancy(fn (): bool => DB::transaction(function () use ($userId): bool {
            $user = User::onlyTrashed()->whereKey($userId)->where('purge_after', '<=', now())->whereNull('purged_at')->lockForUpdate()->first();
            if ($user === null || Workspace::withTrashed()->where('owner_id', $userId)->exists()) {
                return false;
            }

            foreach (['data_exports', 'exports'] as $table) {
                foreach (DB::table($table)->where('user_id', $userId)->whereNotNull('path')->get(['disk', 'path']) as $file) {
                    StoredFiles::delete((string) $file->disk, (string) $file->path);
                }
            }
            // All of it was theirs alone. What they paid is an expense like any other.
            DB::table('zakat_profiles')->where('owner_user_id', $userId)->delete();
            DB::table('zakat_calculations')->where('owner_user_id', $userId)->delete();
            // Before the accounts, as whoever changes one does. What a shared one is worth, and who entered it, stays.
            DB::table('holdings')->where('owner_user_id', $userId)->delete();
            $this->erasePrivateAccounts->handle($userId);

            // Their chats with Claude go with the consent.
            foreach (['ai_consents', 'onboarding_responses', 'data_exports', 'notifications', 'notification_preferences', 'push_devices', 'user_devices', 'user_ui_prefs', 'transaction_templates', 'workspace_members', 'product_events', 'admin_user_notes', 'announcement_people', 'sessions'] as $table) {
                DB::table($table)->where('user_id', $userId)->delete();
            }
            // What Claude cost stays in the bill, and no longer says for whom or where.
            DB::table('ai_jobs')->where('user_id', $userId)->update(['user_id' => null, 'workspace_id' => null]);
            // What only they have ever seen.
            foreach (['calendar_feeds', 'forecast_scenarios', 'exports'] as $table) {
                DB::table($table)->where('user_id', $userId)->delete();
            }
            // What only their own spending reached.
            DB::table('budget_alerts')->where('for_user_id', $userId)->delete();
            $user->tokens()->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            // Invitations to their address that they never accepted.
            DB::table('workspace_members')->whereNull('user_id')->whereRaw('lower(invited_email) = ?', [mb_strtolower($user->email)])->delete();
            DB::table('workspace_members')->where('invited_by', $userId)->update(['invited_by' => null]);
            DB::table('contacts')->where('linked_user_id', $userId)->update(['linked_user_id' => null]);
            $this->forgetFeedback($userId);
            $this->forgetInLogs($user);

            $user->forceFill([
                'name' => __('account_data::user.deleted', locale: $user->locale),
                // The column is unique and required. `.invalid` never exists (RFC 2606).
                'email' => "{$userId}@deleted.invalid",
                'phone' => null,
                'password' => Str::random(64),
                'remember_token' => null,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'email_verified_at' => null,
                'last_workspace_id' => null,
                'referred_by_code' => null,
                'purge_after' => null,
                'purged_at' => now(),
            ])->saveQuietly();

            return true;
        }));
    }

    /** What they told us goes. An idea that everybody sees stays, and is nobody's. */
    private function forgetFeedback(string $userId): void
    {
        DB::table('feedback_votes')->where('user_id', $userId)->delete();
        DB::table('feedback_items')->where('user_id', $userId)->where('is_public', true)->update([
            'user_id' => null, 'workspace_id' => null, 'page' => null, 'answer' => null, 'answered_at' => null, 'answer_emailed' => null, 'admin_note' => null,
        ]);
        $private = DB::table('feedback_items')->where('user_id', $userId);
        DB::table('admin_audit_log')->where('subject_type', 'feedback')->whereIn('subject_id', $private->clone()->select('id'))->update(['subject_label' => null]);
        $private->delete();
    }

    /** What happened in a workspace stays readable, without the address and the device it was done from. */
    private function forgetInLogs(User $user): void
    {
        DB::table('activity_log')->where('private_to', $user->id)->delete();
        DB::table('activity_log')->where('user_id', $user->id)->update(['ip' => null, 'user_agent' => null]);
        DB::table('activity_log')->whereRaw("lower(changes->>'invited_email') = ?", [mb_strtolower($user->email)])->update(['changes' => DB::raw("changes - 'invited_email'")]);
        // What an admin typed about them, and what they called their device.
        DB::table('admin_audit_log')->where('subject_type', 'user')->where('subject_id', $user->id)->update(['subject_label' => null, 'changes' => DB::raw("changes - 'reason' - 'device'")]);
        DB::table('admin_impersonations')->where('user_id', $user->id)->update(['reason' => '']);
    }
}
