<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Auth\Models\User;
use App\Modules\CreditCards\Actions\AddReward;
use App\Modules\CreditCards\Actions\CloseStatements;
use App\Modules\CreditCards\Actions\SaveCard;
use App\Modules\CreditCards\Models\CardStatement;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

/** The body of PUT /accounts/{id}/card: statements on the 5th, to pay by the 25th, at least 5%. */
function cardTerms(string $currency = 'EGP', array $data = []): array
{
    return ['limit' => money(5000000, $currency), 'statement_day' => 5, 'due_day' => 25, ...$data];
}

/** A card with settings, and with what it owes at the start. */
function cardOf(Workspace $workspace, array $data = [], int $owes = 0, array $account = [], ?User $as = null): Account
{
    $account = Accounts::make($workspace, ['type' => 'credit_card', 'name' => 'Visa', 'opening_on' => '2026-01-01', ...$account], -$owes, $as);
    $data = array_map(fn (mixed $value) => is_array($value) ? Money::fromArray($value) : $value, cardTerms($account->currency, $data));
    Tenants::within($workspace, fn () => app(SaveCard::class)->handle($account, $data), as: $as ?? $workspace->owner);

    return $account;
}

/** What the daily job does. */
function closeCards(Workspace $workspace): void
{
    app(WorkspaceContext::class)->runAs($workspace, fn () => app(CloseStatements::class)->handle());
}

/** A purchase below zero, money onto the card above zero. */
function onCard(Workspace $workspace, Account $card, int $amount, string $day): Transaction
{
    return $amount < 0 ? Transactions::expense($workspace, $card, -$amount, ['occurred_on' => $day]) : Transactions::income($workspace, $card, $amount, ['occurred_on' => $day]);
}

/** @return list<array{string, string, string}> the days of each, the first one first */
function statementDays(Workspace $workspace, Account $card): array
{
    return Tenants::within($workspace, fn () => CardStatement::query()->where('account_id', $card->id)->orderBy('period_end_on')->get()
        ->map(fn (CardStatement $one) => [$one->period_start_on, $one->period_end_on, $one->due_on])->all());
}

/**
 * The statements of a card, worked out slowly and without any code of the app: day after day, one transaction after the other.
 *
 * @param  array<string, array{int, int}>  $remembered  what the paid ones came to and what had come in until their day, by statement day, kept from one call to the next
 * @return array<string, array{int, int, int, string, string|null}> balance, minimum, paid, status and the day it was paid, by statement day
 */
function recountStatements(Workspace $workspace, Account $card, string $today, array &$remembered): array
{
    return Tenants::within($workspace, function () use ($card, $today, &$remembered): array {
        $opening = (int) DB::table('accounts')->where('id', $card->id)->value('opening_balance_amount');
        $moves = DB::table('transactions')->where('account_id', $card->id)->where('status', 'posted')->whereNull('deleted_at')->orderBy('occurred_on')->get(['occurred_on', 'direction', 'amount'])->all();
        $found = [];
        foreach (DB::table('card_statements')->where('account_id', $card->id)->orderBy('period_end_on')->get() as $statement) {
            $owed = -$opening;
            $came = [];
            $cameBefore = 0;
            foreach ($moves as $move) {
                if ($move->occurred_on <= $statement->period_end_on) {
                    $owed += $move->direction === 'out' ? $move->amount : -$move->amount;
                    $cameBefore += $move->direction === 'in' ? $move->amount : 0;
                } elseif ($move->direction === 'in') {
                    $came[] = [$move->occurred_on, (int) $move->amount];
                }
            }
            $end = $statement->period_end_on;
            if (isset($remembered[$end]) && array_sum(array_column($came, 1)) >= $remembered[$end][0] && $cameBefore >= $remembered[$end][1]) {
                $owed = $remembered[$end][0];
            } else {
                unset($remembered[$end]);
            }
            // Pound by pound, as somebody would pay it.
            [$left, $paidOn] = [max($owed, 0), null];
            foreach ($came as [$day, $amount]) {
                if ($left > 0) {
                    $left -= min($left, $amount);
                    $paidOn = $left === 0 ? $day : null;
                }
            }
            $paid = max($owed, 0) - $left;
            if ($left === 0 && $today > ($owed > 0 ? $end : $statement->due_on)) {
                $remembered[$end] ??= [$owed, $cameBefore];
            }
            $minimum = (int) ceil(round(max($owed, 0) * $statement->min_payment_percent / 100, 6));
            $found[$end] = [$owed, $minimum, $paid, match (true) {
                $left === 0 => 'paid',
                $today > $statement->due_on && $paid < $minimum => 'overdue',
                $paid > 0 => 'partial',
                default => 'open',
            }, $paidOn];
        }

        return $found;
    });
}

/** Seven points, written down. */
function rewardOn(Workspace $workspace, Account $card): void
{
    Tenants::within($workspace, fn () => app(AddReward::class)->handle($card, ['kind' => 'points', 'value' => 7]));
}
