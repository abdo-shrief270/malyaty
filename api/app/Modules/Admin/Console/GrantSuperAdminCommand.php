<?php

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Actions\GrantSuperAdmin;
use App\Modules\Auth\Models\User;
use DomainException;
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

        try {
            $granted = $grant->handle($user);
        } catch (DomainException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
        $this->components->info($granted ? "{$user->email} is now a super-admin." : "{$user->email} is a super-admin already.");

        if (! $user->hasTwoFactorEnabled()) {
            $this->components->warn(config('admin.require_two_factor')
                ? 'This user has no two-factor authentication and is refused by the panel until they switch it on in the app.'
                : 'This user has no two-factor authentication: their password alone opens the panel. Have them switch it on in the app now.');
        }

        return self::SUCCESS;
    }
}
