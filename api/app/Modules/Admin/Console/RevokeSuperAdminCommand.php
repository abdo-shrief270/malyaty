<?php

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Actions\RevokeSuperAdmin;
use App\Modules\Auth\Models\User;
use Illuminate\Console\Command;

final class RevokeSuperAdminCommand extends Command
{
    protected $signature = 'admin:revoke {email : The email address of the super-admin}';

    protected $description = 'Take the super-admin away from a user';

    public function handle(RevokeSuperAdmin $revoke): int
    {
        // A suspended super-admin must be revocable too.
        $user = User::withTrashed()->where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();
        if ($user === null) {
            $this->components->error('No user has this email address.');

            return self::FAILURE;
        }

        $revoke->handle($user)
            ? $this->components->info("{$user->email} is no longer a super-admin.")
            : $this->components->info("{$user->email} was not a super-admin.");

        return self::SUCCESS;
    }
}
