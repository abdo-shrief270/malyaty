<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Categories\Actions\CreateCategory;
use App\Modules\Categories\Actions\FindOrCreateTags;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Models\Tag;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Collection;

require_once __DIR__.'/../../Contacts/Tests/Helpers.php';

/** What the balance of an account is now, in minor units. */
function balanceOf(Account $account): int
{
    return Tenants::within(Workspace::query()->findOrFail($account->workspace_id), fn () => Account::query()->findOrFail($account->id)->current_balance->amount);
}

function categoryOf(Workspace $workspace, string $name = 'Food', string $kind = Category::EXPENSE, ?Category $parent = null): Category
{
    return Tenants::within($workspace, fn () => app(CreateCategory::class)->handle(['name' => $name, 'kind' => $kind, 'parent_id' => $parent?->id]), as: $workspace->owner);
}

function tagOf(Workspace $workspace, string $name): Tag
{
    return Tenants::within($workspace, fn () => app(FindOrCreateTags::class)->handle([$name])->firstOrFail(), as: $workspace->owner);
}

/** The row as it is stored. */
function stored(Workspace $workspace, Transaction|string $transaction): Transaction
{
    return Tenants::within($workspace, fn () => Transaction::query()->with(['lines', 'legs'])->findOrFail($transaction instanceof Transaction ? $transaction->id : $transaction));
}

/** @return array{amount: int, currency: string} */
function money(int $amount, string $currency = 'EGP'): array
{
    return ['amount' => $amount, 'currency' => $currency];
}

/** @return Collection<int, ActivityLog> */
function logOf(Workspace $workspace, string $subjectId): Collection
{
    return Tenants::within($workspace, fn () => ActivityLog::query()->where('subject_id', $subjectId)->orderBy('id')->get());
}

/** Everybody else a private row has to be hidden from: the owner of the workspace, an admin and another member, whatever their role allows. */
function everybodyElse(Workspace $workspace): array
{
    return ['owner' => $workspace->owner, 'admin' => Tenants::member($workspace, 'admin'), 'member' => Tenants::member($workspace)];
}
