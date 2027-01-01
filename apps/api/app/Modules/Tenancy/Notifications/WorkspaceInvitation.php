<?php

namespace App\Modules\Tenancy\Notifications;

use App\Modules\Auth\Notifications\ActionEmail;
use App\Modules\Kernel\Queue\GoesStale;
use App\Modules\Tenancy\Support\InviteToken;

/** The invitation email, written in the workspace's language. Its link opens `/invites/{token}` in the web app. */
final class WorkspaceInvitation extends ActionEmail implements GoesStale
{
    public function __construct(string $url, public readonly string $workspaceName, public readonly string $inviterName)
    {
        parent::__construct($url);
    }

    /** As long as its link works. */
    public static function freshFor(): int
    {
        return InviteToken::DAYS_VALID * 1440;
    }

    protected function texts(): string
    {
        return 'tenancy::mail.invite';
    }

    /**
     * @return array<string, string>
     */
    protected function replacements(): array
    {
        return ['workspace' => $this->workspaceName, 'inviter' => $this->inviterName];
    }
}
