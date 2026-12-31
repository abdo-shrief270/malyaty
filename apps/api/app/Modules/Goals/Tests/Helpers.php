<?php

use App\Modules\Auth\Models\User;
use App\Modules\Goals\Actions\AddContribution;
use App\Modules\Goals\Actions\SaveGoal;
use App\Modules\Goals\Models\Goal;
use App\Modules\Goals\Models\GoalContribution;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

/** A goal in pounds, made by the owner or the user. */
function goalOf(Workspace $workspace, int $target = 10000, array $data = [], ?User $by = null): Goal
{
    return Tenants::within($workspace, fn () => app(SaveGoal::class)->handle(null, ['name' => 'Car', 'target' => Money::of($target, 'EGP'), ...$data]), as: $by ?? $workspace->owner);
}

function putAside(Workspace $workspace, Goal $goal, int $amount, ?Transaction $from = null, array $data = [], ?User $by = null): GoalContribution
{
    return Tenants::within($workspace, fn () => app(AddContribution::class)->handle($goal, ['amount' => Money::of($amount, $goal->currency), 'transaction_id' => $from?->id, ...$data]), as: $by ?? $workspace->owner);
}

/** [status, saved] of a goal as anybody counts it. */
function goalState(Workspace $workspace, Goal|string $goal): array
{
    return Tenants::within($workspace, function () use ($goal): array {
        $goal = Goal::query()->withSaved()->findOrFail($goal instanceof Goal ? $goal->id : $goal);

        return [$goal->status, (int) $goal->saved];
    });
}
