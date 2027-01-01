<?php

use App\Modules\Auth\Models\User;
use App\Modules\Budgets\Actions\SwitchBudgetMode;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Support\Dimensions;
use Illuminate\Support\Carbon;
use Tests\TestCase;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

/** Another mode from the month it is now. The object goes along, as a request would read it. */
function planBy(Workspace $workspace, string $mode, ?array $targets = null): void
{
    Tenants::within($workspace, fn () => app(SwitchBudgetMode::class)->handle($mode, $targets), as: $workspace->owner);
    $workspace->refresh();
}

/** @return array<string, mixed> */
function budgetStatus(TestCase $test, Workspace $workspace, ?User $user = null, ?string $month = null): array
{
    return Tenants::as($test, $user ?? $workspace->owner, $workspace)->getJson('/api/v1/budgets/status'.($month === null ? '' : "?month={$month}"))->assertOk()->assertContract()->json('data');
}

/** @return array<string, mixed> */
function envelopesOf(TestCase $test, Workspace $workspace, ?User $user = null, ?string $month = null): array
{
    return Tenants::as($test, $user ?? $workspace->owner, $workspace)->getJson('/api/v1/envelopes'.($month === null ? '' : "?month={$month}"))->assertOk()->assertContract()->json('data');
}

/**
 * A usage without currencies: [amount, carried over, spent, left, percent].
 *
 * @param  array<string, mixed>  $usage
 * @return array{int, int, int, int, int|null}
 */
function usageOf(array $usage): array
{
    return [$usage['amount']['amount'], $usage['carried_over']['amount'], $usage['spent']['amount'], $usage['left']['amount'], $usage['percent']];
}

/** What a category or its parent is, without its id: [name => usage]. */
function usagesByName(array $rows): array
{
    return array_combine(array_map(fn (array $row) => ($row['category'] ?? $row['budget']['category'])['name'], $rows), array_map(usageOf(...), $rows));
}

/** A cost center for the tests, whose module does not exist yet. */
function costCenter(): string
{
    app(Dimensions::class)->register('cost_center_id', fn () => null);

    return '01j0000000000000000000c0st';
}

/** The 20th of this month, later. */
function goToMonth(string $month): void
{
    Carbon::setTestNow("{$month}-20 10:00:00");
}
