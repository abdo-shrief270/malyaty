<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Actions\CreateDue;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Support\MetalPrices;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Kernel\Money\Money;
use App\Modules\Scheduled\Actions\ConfirmOccurrence;
use App\Modules\Scheduled\Actions\SettleEarly;
use App\Modules\Scheduled\Actions\SkipOccurrence;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../../Reports/Tests/Helpers.php';

// Whatever two members have, shared and private, in whatever currencies: the API says what a slow count of plain rows says, for each of them.
it('agrees with a slow recount for everybody', function (int $seed) {
    $this->travelTo('2026-10-15 09:00:00');
    $random = new Randomizer(new Mt19937($seed));
    $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];
    $day = fn (string $from = '2025-06-01') => date('Y-m-d', $random->getInt(strtotime($from), strtotime('2026-10-15')));
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($workspace, 'holdings', 'multi_currency');
    $users = [$workspace->owner, Tenants::member($workspace, 'admin')];
    foreach (['2025-01-01', '2025-12-01', '2026-06-10'] as $on) {
        Rates::feed($on, ['EGP' => (string) $random->getInt(40, 60), 'KWD' => '0.30712', 'EUR' => '0.9'.$random->getInt(1, 9)]);
        Metals::feed($on, '26'.$random->getInt(10, 99).'.40');
    }
    Metals::own($workspace, '2026-03-15', 555500);

    $accounts = [];
    foreach (range(1, 8) as $number) {
        $user = $pick($users);
        $accounts[] = [Accounts::make($workspace, ['currency' => $pick(['EGP', 'EGP', 'USD', 'KWD', 'EUR']), 'opening_on' => $day(), 'visibility' => $pick(['workspace', 'private'])], $random->getInt(-50000, 100000), $user), $user];
    }
    foreach (range(1, 60) as $number) {
        [$account, $user] = $pick($accounts);
        $pick([true, false]) ? Transactions::income($workspace, $account, $random->getInt(1, 90000), ['occurred_on' => $day()], $user) : Transactions::expense($workspace, $account, $random->getInt(1, 90000), ['occurred_on' => $day()], $user);
    }
    foreach (range(1, 14) as $number) {
        $user = $pick($users);
        $bought = $pick([null, $day()]);
        $currency = $pick(['EGP', 'USD', 'KWD']);
        $type = $pick(['vehicle', 'property', 'gold', 'certificate']);
        $paid = Money::of($random->getInt(1, 900000), $currency);
        $holding = holdingOf($workspace, [
            'type' => $type, 'visibility' => $pick(['workspace', 'private']), 'purchased_on' => $bought,
            ...match ($type) {
                'gold' => ['grams' => $random->getInt(0, 90).'.'.$random->getInt(1, 9999), 'karat' => $pick([18, 21, 22, 24])],
                'certificate' => ['purchase_amount' => $paid],
                default => ['worth' => Money::of($random->getInt(1, 900000), $currency), ...$pick([true, false]) ? ['purchase_amount' => $paid] : []],
            },
        ], $user);
        for ($i = $type === 'gold' ? 0 : $random->getInt(0, 3); $i > 0; $i--) {
            valueHolding($workspace, $holding, $random->getInt(0, 900000), $day($bought ?? '2025-06-01'), $user);
        }
        if ($random->getInt(0, 3) === 0) {
            changeHolding($workspace, $holding, ['is_archived' => true, 'ended_on' => $day($bought ?? '2025-06-01')], $user);
        }
    }
    foreach (range(1, 6) as $number) {
        $user = $pick($users);
        $currency = $pick(['EGP', 'USD']);
        $this->travelTo($day().' 12:00:00');
        $due = Tenants::within($workspace, fn () => app(CreateDue::class)->handle([...dueData(contactOf($workspace, "P{$number}")), 'direction' => $pick(['payable', 'payable', 'receivable']), 'amount' => Money::of(50000, $currency)]), as: $user);
        $this->travelTo('2026-10-15 09:00:00');
        foreach ($accounts as [$account, $by]) {
            if ($account->currency === $currency && $random->getInt(0, 1) === 0) {
                Tenants::as($this, $by, $workspace)->postJson("/api/v1/dues/{$due->id}/settle", ['account_id' => $account->id, 'amount' => money($random->getInt(1, 20000), $currency), 'occurred_on' => $day()]);
            }
        }
    }

    // Loans and instalments: written down on any day, paid late, early or not at all, and one of them all at once.
    foreach (range(1, 4) as $number) {
        [$account, $user] = $pick(array_values(array_filter($accounts, fn (array $one) => $one[0]->opening_on <= '2026-06-01')) ?: $accounts);
        $this->travelTo($written = $day(max('2026-01-01', $account->opening_on)).' 12:00:00');
        $item = repeatingItem($workspace, $account, [
            'title' => "Plan {$number}", 'schedule' => ['frequency' => 'monthly', 'starts_on' => substr($written, 0, 10), 'total_occurrences' => 6],
            ...$pick([['kind' => 'installment', 'amount' => money($random->getInt(1, 9000), $account->currency)], ['kind' => 'loan', 'direction' => $pick(['outflow', 'outflow', 'inflow']), 'loan' => ['principal' => money($random->getInt(600, 90000), $account->currency), 'annual_rate' => '12', 'method' => 'flat']]]),
        ], $user);
        $this->travelTo('2026-10-15 09:00:00');
        Tenants::within($workspace, function () use ($item, $random, $day, $written): void {
            foreach ($item->occurrences()->orderBy('due_on')->limit($random->getInt(0, 4))->get() as $one) {
                match ($random->getInt(0, 4)) {
                    0 => app(SkipOccurrence::class)->handle($one),
                    1 => null,
                    default => app(ConfirmOccurrence::class)->handle($one, ['occurred_on' => $day($random->getInt(0, 3) === 0 ? date('Y-m-d', strtotime($written.' -20 days')) : substr($written, 0, 10))]),
                };
            }
            if ($random->getInt(0, 1) === 0) {
                app(SettleEarly::class)->handle($item, ['occurred_on' => $day(substr($written, 0, 10))]);
            }
        }, as: $user);
    }

    $rows = fn (string $table) => Tenants::within($workspace, fn () => DB::table($table)->get());
    [$allAccounts, $entries, $holdings, $valuations, $dues, $payments, $items, $occurrences] = array_map($rows, ['accounts', 'transactions', 'holdings', 'holding_valuations', 'dues', 'due_payments', 'scheduled_items', 'scheduled_occurrences']);
    foreach ($users as $user) {
        $seen = fn (object $row): bool => $row->visibility === 'workspace' || $row->owner_user_id === $user->id;
        $count = fn (string $on): array => Tenants::within($workspace, function () use ($on, $seen, $allAccounts, $entries, $holdings, $valuations, $dues, $payments, $items, $occurrences): array {
            $inBase = fn (int $amount, string $currency): int => app(ExchangeRates::class)->find($currency, 'EGP', $on)->convert(Money::of($amount, $currency))->amount;
            $assets = $liabilities = 0;
            $positive = [];
            foreach ($allAccounts->filter($seen) as $account) {
                $balance = $account->opening_on <= $on ? $account->opening_balance_amount : 0;
                foreach ($entries->where('account_id', $account->id)->where('status', 'posted')->where('occurred_on', '<=', $on) as $entry) {
                    $balance += $entry->direction === 'in' ? $entry->amount : -$entry->amount;
                }
                $balance > 0 ? $positive[$account->currency] = ($positive[$account->currency] ?? 0) + $balance : $liabilities += $inBase(-$balance, $account->currency);
            }
            foreach ($positive as $currency => $sum) {
                $assets += $inBase($sum, $currency);
            }
            foreach ($holdings->filter($seen) as $holding) {
                if ($holding->purchased_on > $on || ($holding->ended_on !== null && $holding->ended_on <= $on)) {
                    continue;
                }
                if ($holding->type === 'gold') {
                    $units = bcmul($holding->grams, (string) app(MetalPrices::class)->find('gold', $holding->karat, $on)->price->amount, 4);
                    $assets += (int) bcadd($units, '0.5', 0);

                    continue;
                }
                $of = $valuations->where('holding_id', $holding->id)->sortBy('valued_on');
                $worth = $of->where('valued_on', '<=', $on)->last()->amount ?? match (true) {
                    $holding->type === 'certificate', $holding->purchased_on !== null && $holding->purchase_amount !== null => $holding->purchase_amount,
                    default => $of->first()->amount,
                };
                $assets += $inBase($worth, $holding->currency);
            }
            foreach ($dues->where('direction', 'payable') as $due) {
                $paid = $payments->where('due_id', $due->id)->map(fn (object $payment) => [$entries->firstWhere('id', $payment->transaction_id)->occurred_on, $payment->amount]);
                if (min(substr($due->created_at, 0, 10), $paid->min(0) ?? '9999') <= $on) {
                    $liabilities += $inBase($due->amount - $paid->filter(fn (array $one) => $one[0] <= $on)->sum(1), $due->currency);
                }
            }

            foreach ($items->filter($seen)->whereIn('kind', ['loan', 'installment'])->where('direction', 'outflow') as $item) {
                $owed = 0;
                $since = substr($item->created_at, 0, 10);
                foreach ($occurrences->where('scheduled_item_id', $item->id) as $one) {
                    $by = $one->settled_with_id === null ? $one : $occurrences->firstWhere('id', $one->settled_with_id);
                    $paidOn = $by->status === 'posted' ? $entries->firstWhere('id', $by->transaction_id)->occurred_on : null;
                    $since = min($since, $paidOn ?? $since);
                    $owed += $one->status === 'open' || ($paidOn !== null && $paidOn > $on) ? $one->principal_amount : 0;
                }
                $liabilities += $since <= $on ? $inBase($owed, $item->currency) : 0;
            }

            return [$assets, $liabilities, $assets - $liabilities];
        });
        $today = Tenants::as($this, $user, $workspace)->getJson('/api/v1/net-worth')->assertOk()->assertContract()->json('data');
        $history = Tenants::as($this, $user, $workspace)->getJson('/api/v1/net-worth/history?months=14')->assertOk()->json('data');
        $start = $allAccounts->filter($seen)->min('opening_on');
        expect([$today['assets']['amount'], $today['liabilities']['amount'], $today['net']['amount']])->toBe($count('2026-10-15'))->and($history)->not->toBe([]);
        $expected = [];
        for ($back = 14; $back >= 0; $back--) {
            $on = date('Y-m-d', mktime(12, 0, 0, 10 - $back, 15, 2026));
            if ($on >= $start) {
                $expected[] = [$on, ...$count($on)];
            }
        }
        expect(array_map(fn (array $point) => [$point['on'], $point['assets']['amount'], $point['liabilities']['amount'], $point['net']['amount']], $history))->toBe($expected);
        expect(array_slice(widgetFor($this, $workspace, $user, 'net_worth')['points'], -3))->toBe(array_slice($history, -3));
    }
})->with(range(1, 6));
