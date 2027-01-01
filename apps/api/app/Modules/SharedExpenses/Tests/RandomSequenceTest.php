<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\PeopleLedger\Support\Loans;
use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/ConcurrentSplitting.php';

it('keeps balances, dues and what everybody owes right, whatever happens in whatever order', function (int $seed) {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    foreach (['people_ledger', 'shared_expenses'] as $module) {
        Features::enable($workspace, $module);
    }
    $random = new Randomizer(new Mt19937($seed));
    $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];
    $do = fn (array $work): string => Tenants::within($workspace, fn () => performSplitting($work), as: $workspace->owner);
    $accounts = [Accounts::make($workspace, [], 1000000)->id, Accounts::make($workspace, ['visibility' => 'private'], 1000000, $workspace->owner)->id];
    $contacts = array_map(fn (string $name) => contactOf($workspace, $name)->id, ['Sara', 'Mona', 'Karim', 'Hany']);
    $people = fn (): array => $random->pickArrayKeys(array_flip($contacts), $random->getInt(1, 4));
    $ids = fn (string $what): array => Tenants::within($workspace, fn () => match ($what) {
        'dues' => Due::query()->orderBy('id')->pluck('id')->all(),
        'loans' => Loans::query()->orderBy('id')->pluck('id')->all(),
        default => SharedExpense::query()->orderBy('id')->pluck('id')->all(),
    }) ?: ['01jabcdefghjkmnpqrstvwxyz0'];

    $answers = [];
    foreach (range(1, 70) as $step) {
        $answers[] = $do(match ($random->getInt(0, 11)) {
            0, 1 => ['lend', $pick($contacts), $pick($accounts), $random->getInt(1, 5000)],
            2, 3 => ['dine', $pick($accounts), $people(), $random->getInt(1, 5000)],
            4 => ['split', Transactions::expense($workspace, Tenants::within($workspace, fn () => Account::query()->findOrFail($accounts[0])), $random->getInt(5, 900))->id, $people()],
            5, 6 => ['settle', $pick($ids('dues')), $pick($accounts), $random->getInt(1, 2500)],
            7 => ['settle', $pick($ids('dues')), $pick($accounts)],
            8 => ['take_off', $pick($ids('dues'))],
            9 => ['reshare', $pick($ids('splits')), $people()],
            10 => $pick([['burden', $pick($ids('splits')), $pick($contacts)], ['unsplit', $pick($ids('splits')), $pick([true, false])]]),
            11 => ['call_off', $pick($ids('loans'))],
        });
        Transactions::assertBalanced($workspace);
        assertDuesAddUp($workspace);
        assertSplitsAddUp($workspace);
    }
    expect(count(array_keys($answers, 'ok', true)))->toBeGreaterThan(35);

    // What everybody owes, and what was spent, added up from the rows alone.
    $owed = Tenants::within($workspace, fn () => DB::table('dues')->where('workspace_id', $workspace->id)->whereIn('status', ['open', 'partial'])->groupBy('contact_id')->selectRaw('contact_id, sum(amount - settled_amount) as owed')->pluck('owed', 'contact_id')->map(fn (string $sum) => (int) $sum)->sortKeys()->all());
    $client = fn () => Tenants::as($this, $workspace->owner, $workspace);
    $answer = $client()->getJson('/api/v1/people-balances')->assertOk()->assertContract();
    expect(collect($answer->json('data'))->mapWithKeys(fn (array $row) => [$row['contact']['id'] => $row['receivable']['remaining_in_base']['amount']])->sortKeys()->all())->toBe($owed)
        ->and($answer->json('meta.totals.receivable.remaining.amount'))->toBe(array_sum($owed));
    foreach ($contacts as $contactId) {
        $open = Tenants::within($workspace, fn () => Contact::query()->findOrFail($contactId)->openBalance());
        expect(array_sum(array_map(fn ($money) => $money->amount, $open['receivable'])))->toBe($owed[$contactId] ?? 0);
    }
    $spent = Tenants::within($workspace, fn () => (int) DB::table('shared_expenses')->where('workspace_id', $workspace->id)->sum('own_amount')
        + (int) DB::table('transactions')->where('workspace_id', $workspace->id)->where('type', 'expense')->where('status', 'posted')->whereNull('source_ref')->whereNotIn('id', DB::table('shared_expenses')->select('transaction_id'))->sum('amount'));
    $day = now($workspace->timezone);
    $trend = $client()->getJson("/api/v1/reports/trend?from={$day->startOfMonth()->toDateString()}&to={$day->endOfMonth()->toDateString()}")->assertOk()->json('data.totals');
    expect([$trend['income']['amount'], $trend['expense']['amount']])->toBe([0, $spent]);
})->with([203, 1, 2, 3]);
