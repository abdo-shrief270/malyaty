<?php

namespace App\Modules\AccountData\Console;

use App\Modules\AccountData\Actions\PruneDataExports;
use App\Modules\AccountData\Actions\PurgeUser;
use App\Modules\AccountData\Actions\PurgeWorkspace;
use App\Modules\Auth\Models\User;
use App\Modules\Tenancy\Models\Workspace;
use Closure;
use Illuminate\Console\Command;
use Throwable;

/**
 * Removes for good what its owner deleted long enough ago: workspaces, then accounts, then old copies of data. Runs every
 * night, and by hand after a backup was restored: the backup may hold what was removed since it was made.
 */
final class PurgeCommand extends Command
{
    protected $signature = 'account:purge {--dry-run : Only say how many are due}';

    protected $description = 'Remove deleted accounts and closed workspaces for good once their time is up';

    public function handle(PurgeWorkspace $purgeWorkspace, PurgeUser $purgeUser, PruneDataExports $pruneExports): int
    {
        $workspaces = Workspace::onlyTrashed()->where('purge_after', '<=', now())->orderBy('id')->pluck('id');
        $users = User::onlyTrashed()->where('purge_after', '<=', now())->whereNull('purged_at')->orderBy('id')->pluck('id');

        if ($this->option('dry-run')) {
            $this->components->info("{$workspaces->count()} workspace(s) and {$users->count()} account(s) are due.");

            return self::SUCCESS;
        }

        $failed = 0;
        // One that fails does not keep the others waiting, and is tried again the next night.
        $try = function (Closure $work) use (&$failed): int {
            try {
                return (int) $work();
            } catch (Throwable $e) {
                report($e);
                $failed++;

                return 0;
            }
        };

        $gone = $workspaces->sum(fn (string $id): int => $try(fn () => $purgeWorkspace->handle($id)));
        $forgotten = $users->sum(fn (string $id): int => $try(fn () => $purgeUser->handle($id)));
        $exports = $try(fn () => $pruneExports->handle());

        $this->components->info("{$gone} workspace(s), {$forgotten} account(s) and {$exports} old copies of data removed.");
        $waiting = $users->count() - $forgotten;
        if ($failed > 0 || $waiting > 0) {
            $this->components->error("{$failed} failed, {$waiting} account(s) still wait.");
        }

        return $failed === 0 && $waiting === 0 ? self::SUCCESS : self::FAILURE;
    }
}
