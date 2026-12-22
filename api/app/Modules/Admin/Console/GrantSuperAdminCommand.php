<?php

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Actions\GrantSuperAdmin;
use App\Modules\Auth\Models\User;
use Illuminate\Console\Command;

final class GrantSuperAdminCommand extends Command
{
    protected $signature = 'admin:grant {email : The email address of an existing user}';

    protected $description = 'Make a user a super-admin: they may use the super-admin panel and its endpoints';

    public function handle(GrantSuperAdmin $grant): int
    {
        $user = User::query()->where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();
        if ($user === null) {
            $this->components->error('No user has this email address. The user registers in the app first.');

            return self::FAILURE;
        }

        $grant->handle($user)
            ? $this->components->info("{$user->email} is now a super-admin.")
            : $this->components->info("{$user->email} is a super-admin already.");

        if (! $user->hasTwoFactorEnabled()) {
            $this->components->warn(config('admin.require_two_factor')
                ? 'This user has no two-factor authentication and is refused by the panel until they switch it on in the app.'
                : 'This user has no two-factor authentication. In production the panel refuses super-admins without it.');
        }

        return self::SUCCESS;
    }
}
