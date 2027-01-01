<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Notifications\Support\StopLink;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;

/**
 * Switches one kind of email off for the member named in a genuine link (Support\StopLink), whoever opens it and signed in or
 * not. It can only make it quieter.
 */
final class StopEmails
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ChangePreferences $change) {}

    public function handle(string $workspaceId, string $userId, string $kind): void
    {
        $workspace = Workspace::query()->find($workspaceId);
        if ($workspace === null || User::query()->whereKey($userId)->doesntExist()) {
            return; // Nothing is sent any more.
        }

        $this->context->runAs($workspace, function () use ($userId, $kind): void {
            if (WorkspaceMember::query()->where('user_id', $userId)->doesntExist()) {
                return;
            }
            $keys = $kind === StopLink::DAILY
                // Every kind they ever wanted by email. All others are off.
                ? NotificationPreference::query()->where('user_id', $userId)->where('channels->email', true)->where('event_key', 'not like', '%.%')->pluck('event_key')->all()
                : [StopLink::preference($kind)];
            $this->change->handle($userId, array_fill_keys($keys, ['email' => false]));
        });
    }
}
