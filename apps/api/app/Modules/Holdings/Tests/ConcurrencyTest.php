<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/Concurrent.php';

// Real processes with real connections, as in ConcurrencyTest of Transactions.
beforeEach(function () {
    DB::rollBack();
    $this->travelTo('2026-10-15 09:00:00');
    Queue::fake();
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->actingAs($this->workspace->owner);
    Features::enable($this->workspace, 'holdings', 'scheduled');
    [$this->account, $this->other] = [Accounts::make($this->workspace), Accounts::make($this->workspace)];
    $this->certificate = holdingOf($this->workspace, ['type' => 'certificate', 'return_rate' => '12', 'payout_frequency' => 'monthly', 'matures_on' => '2028-10-15', 'payout_account_id' => $this->account->id]);
    [$this->car, $this->gold] = [holdingOf($this->workspace), holdingOf($this->workspace, ['type' => 'gold'])];
    $this->do = fn (array $work): string => Tenants::within($this->workspace, fn () => performHoldings($work), as: $this->workspace->owner);
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->workspace->owner_id)->delete();
});

it('decides on what the other one left behind', function (array $first, array $second, string $answer) {
    $ids = ['CAR' => $this->car->id, 'CERT' => $this->certificate->id, 'GOLD' => $this->gold->id, 'A' => $this->account->id, 'B' => $this->other->id];
    $fill = fn (array $work): array => array_map(fn (mixed $word) => $ids[$word] ?? $word, $work);
    $aside = workAside($this->workspace, [$fill($first)], 500);
    expect(($this->do)($fill($second)))->toBe($answer)->and(answersOfAll($aside))->toBe(['ok']);
})->with([
    'two estimates of a day' => [['value', 'CAR', 5], ['value', 'CAR', 6], 'ok'],
    'an estimate while the price of gold changes' => [['price', '', 620000], ['value', 'CAR', 6], 'ok'],
    'the price of gold while something is valued' => [['value', 'CAR', 5], ['price', '', 620000], 'ok'],
    'two prices of a day' => [['price', '', 620000], ['price', '', 630000], 'ok'],
    'an estimate of what is deleted' => [['drop', 'CAR'], ['value', 'CAR', 5], 'not_found'],
    'into an account that is being hidden' => [['hide', 'B'], ['into', 'CERT', 'B'], 'validation_failed'],
    'two changes of the payout' => [['rate', 'CERT', '20'], ['end', 'CERT', true], 'ok'],
]);

it('keeps one estimate a day and one plan for a holding', function () {
    $asides = array_map(fn (int $number) => workAside($this->workspace, [['value', $this->car->id, $number], ['price', '', $number], ['plan', $this->certificate->id, $number % 2 === 0], ['plan', $this->certificate->id, true]]), range(1, 5));
    foreach ($asides as $aside) {
        expect(answersOfAll($aside))->toBe(['ok', 'ok', 'ok', 'ok']);
    }
    $counts = Tenants::within($this->workspace, fn () => [$this->car->valuations()->count(), ScheduledItem::query()->count(), Holding::query()->find($this->certificate->id)->scheduled_item_id === ScheduledItem::query()->value('id'), DB::table('metal_prices')->where('workspace_id', $this->workspace->id)->count()]);
    expect($counts)->toBe([1, 1, true, 1]);
});

it('never lets them wait for each other', function () {
    $safe = Accounts::make($this->workspace, ['visibility' => 'private']);
    $secret = holdingOf($this->workspace, ['type' => 'certificate', 'name' => 'Secret', 'visibility' => 'private', 'return_rate' => '12', 'payout_frequency' => 'monthly', 'matures_on' => '2028-10-15', 'payout_account_id' => $safe->id]);
    $plan = function (int $seed) use ($safe, $secret): array {
        $random = new Randomizer(new Mt19937($seed));
        $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];
        $accounts = [$this->account->id, $this->other->id];

        return array_map(fn () => match ($random->getInt(0, 8)) {
            0 => ['value', $this->car->id, $random->getInt(1, 99)],
            1 => ['rate', $pick([$this->certificate->id, $secret->id]), (string) $random->getInt(1, 30)],
            2 => ['into', $this->certificate->id, $pick($accounts)],
            3 => ['end', $this->certificate->id, $pick([true, false])],
            4 => ['plan', $pick([$this->certificate->id, $secret->id]), $pick([true, true, false])],
            5 => ['process', ''],
            6 => [$pick(['hide', 'share']), $pick([...$accounts, $safe->id])],
            7 => ['expense', $pick($accounts), 5],
            8 => ['transfer', ...$pick([$accounts, array_reverse($accounts)]), 5],
        }, range(1, 40));
    };
    $asides = array_map(fn (int $seed) => workAside($this->workspace, $plan($seed)), range(1, 4));
    $answers = array_merge(...array_map(answersOfAll(...), $asides));
    expect(count(array_keys($answers, 'ok', true)))->toBeGreaterThan(60);
    // Whatever came first, nobody reads in a shared plan what only its owner has.
    expect(Tenants::within($this->workspace, fn () => ScheduledItem::query()->where('title', 'Secret')->where('visibility', 'workspace')->count()))->toBe(0);
});
