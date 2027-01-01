<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Testing\FakeClaude;
use App\Modules\Assistant\Models\ProposedAction;
use App\Modules\Auth\Models\User;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;

/** A workspace with cash in it, whose owner agreed to talk to Claude. */
function chatting(object $test, array $attributes = []): void
{
    $test->workspace = Tenants::workspace(null, ['base_currency' => 'EGP', 'locale' => 'en', ...$attributes]);
    $test->owner = $test->workspace->owner;
    $test->claude = FakeClaude::install($test->owner);
    $test->cash = Accounts::make($test->workspace, ['name' => 'Cash', 'type' => 'cash', 'currency' => 'EGP'], 100000);
}

function api(object $test, ?User $as = null, ?Workspace $in = null): object
{
    return Tenants::as($test, $as ?? $test->owner, $in ?? $test->workspace);
}

/** Sends a text in a new chat and gives Claude's message. The queue runs at once in tests. */
function say(object $test, string $text = 'I paid 500 for internet', ?User $as = null): array
{
    return api($test, $as)->postJson('/api/v1/assistant/conversations', ['text' => $text])->assertCreated()->assertContract()->json('data.messages.1');
}

/** Lets Claude prepare this and gives the action. */
function proposed(object $test, string $tool, array $input): array
{
    $test->claude->calls($tool, $input);
    $message = say($test);
    expect($message['status'])->toBe('done')->and($message['actions'])->toHaveCount(1);

    return $message['actions'][0];
}

/** @param  int|null  $revision  of the card that was seen: the one there is now when left out */
function confirm(object $test, string $id, ?User $as = null, ?int $revision = null): object
{
    $revision ??= Tenants::within($test->workspace, fn () => ProposedAction::query()->findOrFail($id)->revision);

    return api($test, $as)->postJson("/api/v1/assistant/actions/{$id}/confirm", ['revision' => $revision]);
}

function transactionsOf(object $test): int
{
    return Tenants::within($test->workspace, fn () => Transaction::query()->count());
}

function actionStatus(object $test, string $id): string
{
    return Tenants::within($test->workspace, fn () => ProposedAction::query()->findOrFail($id)->status);
}

/** @return array<string, mixed> the rows of a card as label => value, or [was, value] for a change */
function rows(array $card): array
{
    return array_column(array_map(fn (array $row) => [$row['label'], $row['was'] === null ? $row['value'] : [$row['was'], $row['value']]], $card['rows']), 1, 0);
}
