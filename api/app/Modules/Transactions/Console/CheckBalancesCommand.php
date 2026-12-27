<?php

namespace App\Modules\Transactions\Console;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Transactions\Actions\CheckBalances;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/** The nightly balance check (docs/01-architecture.md §19). It only reports, unless somebody asks it to repair. */
final class CheckBalancesCommand extends Command
{
    protected $signature = 'transactions:check-balances
        {--workspace=* : Only these workspaces, by id}
        {--repair : Move the balances to the opening balance plus the posted transactions}';

    protected $description = 'Compare every account balance with its posted transactions. Fails when one is off';

    public function handle(WorkspaceContext $context, CheckBalances $check): int
    {
        $only = $this->option('workspace');
        $isRepairing = (bool) $this->option('repair');
        $checked = $drifted = $open = $failed = 0;

        foreach (Workspace::query()->when($only !== [], fn ($query) => $query->whereKey($only))->lazyById(200) as $workspace) {
            $checked++;
            try {
                $drifts = $context->runAs($workspace, fn () => $check->handle($isRepairing));
            } catch (Throwable $e) {
                // The others still get their check.
                report($e);
                $failed++;
                $this->components->error("Workspace {$workspace->id} could not be checked: {$e->getMessage()}");

                continue;
            }
            foreach ($drifts as $drift) {
                $drifted++;
                $open += $drift->isRepaired ? 0 : 1;
                // Ids and the difference: no name and no balance, the account may be private.
                Log::error('An account balance is not the sum of its transactions.', [
                    'workspace_id' => $workspace->id, 'account_id' => $drift->accountId, 'difference' => $drift->difference, 'currency' => $drift->currency, 'repaired' => $drift->isRepaired,
                ]);
                $this->line("{$workspace->id} {$drift->accountId} {$drift->difference} {$drift->currency}".($drift->isRepaired ? ' repaired' : ''));
            }
        }

        $this->components->info("{$checked} workspace(s) checked, {$drifted} balance(s) off".($isRepairing ? ', '.($drifted - $open).' repaired' : '').'.');

        return $open === 0 && $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
