<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Categories\Models\Category;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Actions\ProcessDueOccurrences;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Scheduled\Support\LoanParts;
use App\Modules\Scheduled\Support\OpenDebt;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\PostingRule;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    $this->account = Accounts::make($this->workspace, ['name' => 'Bank'], 10000000);
    $this->client = fn ($user = null, $workspace = null) => Tenants::as($this, $user ?? $this->owner, $workspace ?? $this->workspace)->withHeader('Idempotency-Key', uniqid());
    $this->add = fn (array $body, $user = null): array => ($this->client)($user)->postJson('/api/v1/scheduled-items', $body)->assertCreated()->assertContract()->json('data');
    $this->show = fn (string $id, $user = null): array => ($this->client)($user)->getJson("/api/v1/scheduled-items/{$id}")->assertOk()->assertContract()->json('data');
    $this->settle = fn (string $id, array $body = [], $user = null) => ($this->client)($user)->postJson("/api/v1/scheduled-items/{$id}/early-settle", $body)->assertContract();
    $this->days = fn (string $id, $user = null): array => ($this->client)($user)->getJson("/api/v1/scheduled-occurrences?limit=100&filter[scheduled_item_id]={$id}")->assertOk()->assertContract()->json('data');
    $this->confirm = fn (string $id, array $body = []) => ($this->client)()->postJson("/api/v1/scheduled-occurrences/{$id}/confirm", $body)->assertContract();
    $this->daily = fn () => app(WorkspaceContext::class)->runAs($this->workspace, fn () => app(ProcessDueOccurrences::class)->handle());
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    assertScheduleAddsUp($this->workspace);
});

// Worked out by hand (round half up), principal and interest of each payment.
it('divides a loan as on paper', function (int $principal, string $rate, string $method, array $period, array $parts) {
    expect(LoanParts::of($principal, $rate, $method, $period, count($parts), PHP_INT_MAX))->toBe($parts);
})->with([
    // 1,000.00 at 1% a month: 100000 x 0.01 x 1.030301 / 0.030301 = 34002.2
    'reducing' => [100000, '12', 'reducing', [1, 12], [[33002, 1000], [33332, 670], [33666, 337]]],
    // 10000 yen at 10%: 2552.3 a month
    'reducing, no decimals' => [10000, '10', 'reducing', [1, 12], [[2469, 83], [2489, 63], [2510, 42], [2532, 21]]],
    // 250.000 dinar at 7.5%
    'reducing, three decimals' => [250000, '7.5', 'reducing', [1, 12], [[61917, 1563], [62304, 1176], [62694, 786], [63085, 394]]],
    // 52% a year is 1% a week
    'reducing, by the week' => [100000, '52', 'reducing', [1, 52], [[33002, 1000], [33332, 670], [33666, 337]]],
    // 12% of 1,000.00 for a quarter of a year: 30.00
    'flat' => [100000, '12', 'flat', [1, 12], [[33333, 1000], [33333, 1000], [33334, 1000]]],
    // 10% of 1,000.00 for a quarter of a year: 25.00, which three do not share evenly
    'flat, with a rest' => [100000, '10', 'flat', [1, 12], [[33333, 833], [33333, 833], [33334, 834]]],
    // 5% of 100.000 for two months: 833.3
    'flat, three decimals' => [100000, '5', 'flat', [1, 12], [[50000, 416], [50000, 417]]],
    'no interest' => [100, '0', 'reducing', [1, 12], [[33, 0], [33, 0], [34, 0]]],
    'no interest, flat' => [100, '0.0000', 'flat', [1, 12], [[33, 0], [33, 0], [34, 0]]],
    'one payment' => [100000, '12', 'reducing', [1, 12], [[100000, 1000]]],
]);

it('pays off exactly the loan, whatever its terms', function () {
    $random = new Randomizer(new Mt19937(301));
    $answers = 0;
    for ($run = 0; $run < 400; $run++) {
        $count = $random->getInt(1, $run % 10 === 0 ? 600 : 72);
        $principal = $count * $random->getInt(1, 10 ** $random->getInt(0, 9)) + $random->getInt(0, $count);
        $rate = $random->getInt(0, 60).'.'.str_pad((string) $random->getInt(0, 9999), 4, '0', STR_PAD_LEFT);
        $method = $run % 2 ? 'flat' : 'reducing';
        $parts = LoanParts::of($principal, $rate, $method, [[1, 12], [3, 12], [1, 52], [10, 365]][$run % 4], $count, 10 ** 15);
        if ($parts === null) {
            continue;
        }
        $answers++;
        expect($parts)->toHaveCount($count)->and(array_sum(array_column($parts, 0)))->toBe($principal)
            ->and(min(array_column($parts, 0)))->toBeGreaterThanOrEqual(0)->and(min(array_column($parts, 1)))->toBeGreaterThanOrEqual(0);
        if ($method === 'reducing' && $count > 2) {
            $regular = array_map(array_sum(...), array_slice($parts, 0, -1));
            // All the same, and what the last one takes is the rounding of the others: at most one unit for each, and its interest.
            expect(array_unique($regular))->toHaveCount(1)->and(array_column($parts, 1))->toBe(array_reverse(Arr::sort(array_column($parts, 1))));
        }
    }
    expect($answers)->toBeGreaterThan(300);
});

it('shows every payment of a loan before it is saved, and saves exactly those', function () {
    $body = borrowed($this->account);
    $preview = ($this->client)()->postJson('/api/v1/scheduled-items/preview', ['kind' => 'loan', 'loan' => $body['loan'], ...$body['schedule']])->assertOk()->assertContract()->json('data');
    expect($preview['plan'])->toMatchArray(['amount' => money(34002), 'total' => money(102007), 'total_interest' => money(2007), 'payout' => null])
        ->and($preview['plan']['payments'][2])->toBe(['number' => 3, 'due_on' => '2026-05-15', 'direction' => 'outflow', 'amount' => money(34003), 'principal' => money(33666), 'interest' => money(337)]);

    $loan = ($this->add)($body);
    expect($loan)->toMatchArray(['kind' => 'loan', 'direction' => 'outflow', 'amount' => money(34002), 'category' => null, 'can' => ['update' => true, 'pause' => true, 'resume' => false, 'settle_early' => true, 'delete' => true]])
        ->and($loan['plan'])->toBe(['count' => 3, 'paid' => 0, 'paid_before' => 0, 'total' => money(100000), 'left' => money(100000), 'to_settle' => money(101000), 'is_fixed' => true,
            'loan' => ['principal' => money(100000), 'annual_rate' => '12', 'method' => 'reducing'], 'fee' => null, 'gameya' => null])
        ->and(array_map(fn (array $day) => [$day['due_on'], $day['amount'], $day['principal'], $day['interest']], ($this->days)($loan['id'])))
        ->toBe(array_map(fn (array $one) => [$one['due_on'], $one['amount'], $one['principal'], $one['interest']], $preview['plan']['payments']));
});

it('records the principal as money that changes hands and the interest as spending', function () {
    $loan = ($this->add)(borrowed($this->account));
    [$first, $second] = ($this->days)($loan['id']);
    // It waited since it was added, because it is due today.
    expect($first['transaction']['status'])->toBe('pending')->and(recordedIn($this->workspace, $first['transaction']['id']))->toBe([['loan_paid_back_by_me', false, 33002], ['loan_interest', true, 1000]]);

    // A late fee is more interest. The principal stays.
    expect(($this->confirm)($first['id'], ['amount' => money(35000)])->assertOk()->json('data'))->toMatchArray(['status' => 'posted', 'principal' => money(33002), 'interest' => money(1000)])
        ->and(recordedIn($this->workspace, $first['transaction']['id']))->toBe([['loan_paid_back_by_me', false, 33002], ['loan_interest', true, 1998]]);
    ($this->confirm)($second['id'], ['amount' => money(33331)])->assertValidationFailed(['amount']);
    $paid = ($this->confirm)($second['id'], ['amount' => money(33332)])->assertOk()->json('data.transaction.id');
    expect(recordedIn($this->workspace, $paid))->toBe([['loan_paid_back_by_me', false, 33332]])
        ->and(($this->show)($loan['id'])['plan'])->toMatchArray(['paid' => 2, 'left' => money(33666), 'is_fixed' => true])
        ->and(balanceOf($this->account))->toBe(10000000 - 35000 - 33332);

    // Its amount is not changed behind the back of the plan, and cancelling opens it again.
    ($this->client)()->patchJson("/api/v1/transactions/{$paid}", ['amount' => money(1)])->assertApiError(409, 'transaction_in_use')->assertContract();
    ($this->client)()->patchJson("/api/v1/transactions/{$paid}", ['description' => 'April'])->assertOk()->assertJsonPath('data.in_use_by.module', 'scheduled');
    ($this->client)()->postJson("/api/v1/transactions/{$paid}/void", ['reason' => 'Bounced'])->assertOk();
    expect(($this->show)($loan['id'])['plan'])->toMatchArray(['paid' => 1, 'left' => money(66998)])->and(paymentsOf($this->workspace, $loan['id'])[1])->toBe(['2026-04-15', 34002, 33332, 670, 'open']);
});

it('takes back money that was lent, with the interest as income', function () {
    $loan = ($this->add)(borrowed($this->account, ['direction' => 'inflow', 'title' => 'Lent to a friend', 'posting_mode' => 'auto']));
    [$first] = ($this->days)($loan['id']);
    expect($loan['direction'])->toBe('inflow')->and($first)->toMatchArray(['direction' => 'inflow', 'status' => 'posted'])
        ->and(recordedIn($this->workspace, $first['transaction']['id']))->toBe([['loan_paid_back_to_me', false, 33002], ['loan_interest_earned', true, 1000]])
        ->and(balanceOf($this->account))->toBe(10034002);
});

it('counts what was paid before the app was used, without transactions', function () {
    $loan = ($this->add)(borrowed($this->account, ['paid_before' => 1, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-15', 'total_occurrences' => 2]]));
    expect($loan['plan'])->toMatchArray(['count' => 3, 'paid' => 1, 'paid_before' => 1, 'total' => money(100000), 'left' => money(66998), 'is_fixed' => false])
        ->and(paymentsOf($this->workspace, $loan['id']))->toBe([['2026-04-15', 34002, 33332, 670, 'open'], ['2026-05-15', 34003, 33666, 337, 'open']]);
});

it('pays for a purchase in parts, and the whole of it is spent month by month', function () {
    $category = categoryOf($this->workspace, 'Furniture');
    $item = ($this->add)(repeating($this->account, ['kind' => 'installment', 'title' => 'Sofa', 'amount' => money(25000), 'category_id' => $category->id, 'posting_mode' => 'auto',
        'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-03-15', 'total_occurrences' => 4]]));
    expect($item['plan'])->toMatchArray(['count' => 4, 'paid' => 1, 'total' => money(100000), 'left' => money(75000), 'loan' => null])
        ->and($item['category']['id'])->toBe($category->id)
        ->and(recordedIn($this->workspace, ($this->days)($item['id'])[0]['transaction']['id']))->toBe([['Furniture', true, 25000]]);
});

it('saves in a gameya and gets the pot in its turn', function () {
    $item = ($this->add)(repeating($this->account, ['kind' => 'gameya', 'title' => 'With the neighbours', 'amount' => money(10000), 'turn' => 4, 'paid_before' => 2, 'posting_mode' => 'auto',
        'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-03-15', 'total_occurrences' => 8]]));
    expect($item['plan'])->toMatchArray(['count' => 10, 'paid' => 3, 'total' => money(100000), 'left' => money(70000), 'gameya' => ['turn' => 4, 'turn_on' => '2026-04-15', 'payout' => money(100000)]])
        ->and($item['can']['settle_early'])->toBeFalse();

    Carbon::setTestNow('2026-04-15 10:00:00');
    ($this->daily)();
    $days = ($this->days)($item['id']);
    expect($days)->toHaveCount(9);
    $ofApril = array_values(array_filter($days, fn (array $day) => $day['due_on'] === '2026-04-15'));
    usort($ofApril, fn (array $a, array $b) => $a['direction'] <=> $b['direction']);
    expect(array_map(fn (array $day) => [$day['direction'], $day['amount']['amount'], $day['status'], $day['interest']], $ofApril))->toBe([['inflow', 100000, 'posted', null], ['outflow', 10000, 'posted', null]])
        ->and(recordedIn($this->workspace, $ofApril[0]['transaction']['id']))->toBe([['gameya_received', false, 100000]])
        ->and(recordedIn($this->workspace, $ofApril[1]['transaction']['id']))->toBe([['gameya_paid', false, 10000]])
        ->and(balanceOf($this->account))->toBe(10000000 - 20000 + 100000);
    // Its turn is in the list of money that comes in.
    expect(($this->client)()->getJson('/api/v1/scheduled-occurrences?filter[direction]=inflow')->assertOk()->json('data.*.id'))->toBe([$ofApril[0]['id']]);
    ($this->settle)($item['id'])->assertApiError(409, 'nothing_to_settle');

    // One whose turn has passed brings nothing in.
    $late = ($this->add)(repeating($this->account, ['kind' => 'gameya', 'title' => 'Another', 'amount' => money(10000), 'turn' => 1, 'paid_before' => 2, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-05-15', 'total_occurrences' => 2]]));
    expect($late['plan']['gameya'])->toBe(['turn' => 1, 'turn_on' => null, 'payout' => money(40000)])->and(paymentsOf($this->workspace, $late['id']))->toHaveCount(2);
});

it('divides a whole price over the payments, and the last one takes the rest', function () {
    $body = ['kind' => 'installment', 'title' => 'Sofa', 'account_id' => $this->account->id, 'total' => money(1000000), 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2027-02-01', 'total_occurrences' => 3]];
    $item = ($this->add)($body);
    expect($item['amount'])->toBe(money(333333))->and($item['plan']['total'])->toBe(money(1000000));
    $seen = ($this->client)()->postJson('/api/v1/scheduled-items/preview', ['kind' => 'installment', 'total' => money(1000000), ...$body['schedule']])->assertOk()->json('data.plan.payments');
    expect(array_column($seen, 'amount'))->toBe([money(333333), money(333333), money(333334)]);

    $changed = ($this->client)()->patchJson("/api/v1/scheduled-items/{$item['id']}", ['total' => money(1100000)])->assertOk()->json('data');
    expect($changed['plan']['total'])->toBe(money(1100000))->and($changed['amount'])->toBe(money(366666));

    foreach ([['kind' => 'gameya', 'turn' => 1], ['kind' => 'subscription'], ['total' => ['amount' => 1000000, 'currency' => 'USD']], ['amount' => money(5)], ['total' => money(0)]] as $wrong) {
        ($this->client)()->postJson('/api/v1/scheduled-items', [...$body, ...$wrong])->assertValidationFailed(['total']);
    }
});

it('moves a purchase on a card into instalments', function () {
    $card = Accounts::make($this->workspace, ['type' => 'credit_card', 'name' => 'Visa']);
    $category = categoryOf($this->workspace, 'Appliances');
    $buy = fn (array $data = []) => ($this->client)()->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => $card->id, 'amount' => money(100001), 'occurred_on' => '2026-03-10', 'description' => 'Fridge', 'lines' => [['category_id' => $category->id]], ...$data])->assertCreated()->json('data.id');
    $purchase = $buy();
    $body = ['kind' => 'card_installment', 'title' => 'Fridge', 'account_id' => $card->id, 'fee' => money(500), 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-03-15', 'total_occurrences' => 3]];

    foreach ([['purchase_id' => $buy(['account_id' => $this->account->id])], ['purchase_id' => '01jabcdefghjkmnpqrstvwxyz0'], ['purchase_id' => $purchase, 'kind' => 'installment'], ['purchase_id' => $purchase, 'amount' => money(5)]] as $wrong) {
        ($this->client)()->postJson('/api/v1/scheduled-items', [...$body, ...$wrong, ...($wrong['kind'] ?? null) === 'installment' ? ['fee' => null] : []])->assertValidationFailed(['purchase_id']);
    }
    $item = ($this->add)([...$body, 'purchase_id' => strtoupper($purchase)]);
    expect($item)->toMatchArray(['amount' => money(33333), 'category' => ['id' => $category->id, ...collect($category->refresh())->only(['name', 'icon', 'color'])->all()]])
        ->and($item['plan'])->toMatchArray(['total' => money(100001), 'fee' => money(500), 'left' => money(100001)])
        ->and(paymentsOf($this->workspace, $item['id']))->toBe([['2026-03-15', 33833, 33333, 500, 'open'], ['2026-04-15', 33333, 33333, null, 'open'], ['2026-05-15', 33335, 33335, null, 'open']])
        ->and(stored($this->workspace, $purchase)->status)->toBe('void')->and(balanceOf($card))->toBe(0);
    ($this->confirm)(($this->days)($item['id'])[0]['id'])->assertOk();
    expect(balanceOf($card))->toBe(-33833)->and(recordedIn($this->workspace, ($this->days)($item['id'])[0]['transaction']['id']))->toBe([['Appliances', true, 33333], ['bank_fees', true, 500]]);
    // Another amount is the fee of the bank, or a mistake: the purchase costs what it costs.
    $second = ($this->days)($item['id'])[1]['id'];
    ($this->confirm)($second, ['amount' => money(33332)])->assertValidationFailed(['amount']);
    $paid = ($this->confirm)($second, ['amount' => money(33433)])->assertOk()->json('data.transaction.id');
    expect(recordedIn($this->workspace, $paid))->toBe([['Appliances', true, 33333], ['bank_fees', true, 100]]);
    ($this->client)()->patchJson("/api/v1/transactions/{$paid}", ['amount' => money(1), 'lines' => [['category_id' => $category->id]]])->assertApiError(409, 'transaction_in_use');
    ($this->client)()->postJson("/api/v1/transactions/{$paid}/void", ['reason' => 'x'])->assertOk();

    // It is cancelled by now.
    ($this->client)()->postJson('/api/v1/scheduled-items', [...$body, 'purchase_id' => $purchase])->assertValidationFailed(['purchase_id']);

    // What the bank keeps of the limit.
    expect(Tenants::within($this->workspace, fn () => app(OpenDebt::class)->keptOnCards([$card->id, $this->account->id])))->toBe([$card->id => 66668]);
});

it('shows the instalments of a purchase before it is moved', function () {
    $card = Accounts::make($this->workspace, ['type' => 'credit_card']);
    $purchase = Transactions::expense($this->workspace, $card, 100001);
    $preview = fn (array $body, $user = null) => ($this->client)($user)->postJson('/api/v1/scheduled-items/preview', ['kind' => 'card_installment', 'frequency' => 'monthly', 'starts_on' => '2026-04-15', 'total_occurrences' => 3, ...$body])->assertContract();
    $plan = $preview(['purchase_id' => strtoupper($purchase->id), 'fee' => money(500)])->assertOk()->json('data.plan');
    expect($plan['total'])->toBe(money(100501))->and(array_column($plan['payments'], 'amount'))->toBe([money(33833), money(33333), money(33335)])
        ->and(stored($this->workspace, $purchase)->status)->toBe('posted');

    $member = Tenants::member($this->workspace);
    $hidden = Transactions::expense($this->workspace, Accounts::make($this->workspace, ['type' => 'credit_card', 'visibility' => 'private'], as: $member), 500, as: $member);
    $cash = Transactions::expense($this->workspace, $this->account, 500);
    foreach ([['purchase_id' => $hidden->id], ['purchase_id' => $cash->id], ['purchase_id' => $purchase->id, 'kind' => 'installment'], ['purchase_id' => $purchase->id, 'amount' => money(5)]] as $wrong) {
        $preview($wrong)->assertValidationFailed(['purchase_id']);
    }
});

it('refuses a purchase that says more than instalments can', function () {
    Features::enable($this->workspace, 'projects');
    $card = Accounts::make($this->workspace, ['type' => 'credit_card']);
    [$food, $home] = [categoryOf($this->workspace, 'Groceries'), categoryOf($this->workspace, 'Household')];
    $project = ($this->client)()->postJson('/api/v1/projects', ['name' => 'Website', 'contact_id' => contactOf($this->workspace)->id, 'billing_type' => 'fixed'])->assertCreated()->json('data.id');
    $buy = fn (array $lines) => ($this->client)()->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => $card->id, 'amount' => money(9000), 'occurred_on' => '2026-03-10', 'lines' => $lines])->assertCreated()->json('data.id');
    $move = fn (string $id, array $data = []) => ($this->client)()->postJson('/api/v1/scheduled-items', ['kind' => 'card_installment', 'title' => 'Fridge', 'account_id' => $card->id, 'purchase_id' => $id,
        'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-15', 'total_occurrences' => 3], ...$data])->assertContract();

    $ofProject = $buy([['category_id' => $food->id, 'project_id' => $project]]);
    $move($ofProject, ['category_id' => $food->id])->assertValidationFailed(['purchase_id']);
    $split = $buy([['category_id' => $food->id, 'amount' => money(4000)], ['category_id' => $home->id, 'amount' => money(5000)]]);
    $move($split)->assertValidationFailed(['purchase_id']);
    expect(stored($this->workspace, $split)->status)->toBe('posted');
    $move($split, ['category_id' => $home->id])->assertCreated()->assertJsonPath('data.category.id', $home->id);
});

it('needs the right to cancel a purchase', function () {
    $member = Tenants::member($this->workspace);
    $card = Accounts::make($this->workspace, ['type' => 'credit_card']);
    $purchase = Transactions::expense($this->workspace, $card, 9000);
    $body = ['kind' => 'card_installment', 'title' => 'Fridge', 'account_id' => $card->id, 'purchase_id' => $purchase->id, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-15', 'total_occurrences' => 3]];
    ($this->client)($member)->postJson('/api/v1/scheduled-items', $body)->assertApiError(403, 'forbidden');
    expect(stored($this->workspace, $purchase)->status)->toBe('posted');
    ($this->add)($body);
});

it('pays all that is left at once, and cancelling that opens all of it', function () {
    $loan = ($this->add)(borrowed($this->account));
    $waiting = ($this->days)($loan['id'])[0]['transaction']['id'];
    ($this->confirm)(($this->days)($loan['id'])[0]['id'])->assertOk();
    Carbon::setTestNow('2026-04-15 10:00:00');
    ($this->daily)();
    $waits = ($this->days)($loan['id'])[1]['transaction'];
    expect($waits['status'])->toBe('pending');

    $done = ($this->settle)($loan['id'], ['amount' => money(67500)])->assertOk()->json('data');
    expect($done)->toMatchArray(['status' => 'completed', 'next_on' => null])->and($done['can']['settle_early'])->toBeFalse()
        ->and($done['plan'])->toMatchArray(['paid' => 3, 'left' => money(0), 'total' => money(100000)])
        ->and(stored($this->workspace, $waits['id'])->status)->toBe('void');
    $days = ($this->days)($loan['id']);
    expect(array_map(fn (array $day) => [$day['status'], $day['settled_early'], $day['can']['reopen']], $days))->toBe([['posted', false, false], ['posted', false, false], ['skipped', true, false]])
        ->and(recordedIn($this->workspace, $days[1]['transaction']['id']))->toBe([['loan_paid_back_by_me', false, 66998], ['loan_interest', true, 502]])
        ->and(balanceOf($this->account))->toBe(10000000 - 34002 - 67500);
    ($this->client)()->postJson("/api/v1/scheduled-occurrences/{$days[2]['id']}/reopen")->assertApiError(409, 'settled_early')->assertContract();
    ($this->settle)($loan['id'])->assertApiError(409, 'nothing_to_settle');
    expect(logOf($this->workspace, $loan['id'])->pluck('action')->all())->toContain('scheduled_item.settled_early');

    ($this->client)()->postJson("/api/v1/transactions/{$days[1]['transaction']['id']}/void", ['reason' => 'Not yet'])->assertOk();
    expect(paymentsOf($this->workspace, $loan['id']))->toBe([['2026-03-15', 34002, 33002, 1000, 'posted'], ['2026-04-15', 34002, 33332, 670, 'open'], ['2026-05-15', 34003, 33666, 337, 'open']])
        ->and(($this->show)($loan['id']))->toMatchArray(['status' => 'active', 'next_on' => '2026-04-15'])
        ->and(stored($this->workspace, $waiting)->status)->toBe('posted');
    // A person decides about the one that is due by now.
    ($this->daily)();
    expect(($this->days)($loan['id'])[1]['transaction'])->toBeNull();
});

it('settles instalments with a discount, also while they are paused', function () {
    $category = categoryOf($this->workspace, 'Furniture');
    $item = ($this->add)(repeating($this->account, ['kind' => 'installment', 'amount' => money(25000), 'category_id' => $category->id, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-15', 'total_occurrences' => 4]]));
    ($this->client)()->postJson("/api/v1/scheduled-items/{$item['id']}/pause")->assertOk();
    $other = Accounts::make($this->workspace, ['name' => 'Wallet'], 500000);
    ($this->settle)($item['id'], ['amount' => money(1, 'USD')])->assertValidationFailed(['amount']);
    ($this->settle)($item['id'], ['occurred_on' => '2026-03-16'])->assertStatus(422);
    ($this->settle)($item['id'], ['amount' => money(90000), 'account_id' => $other->id, 'occurred_on' => '2026-03-14'])->assertOk()->assertJsonPath('data.status', 'completed');
    $first = ($this->days)($item['id'])[0];
    expect($first['transaction'])->toMatchArray(['account_id' => $other->id, 'amount' => money(90000), 'occurred_on' => '2026-03-14'])
        ->and(recordedIn($this->workspace, $first['transaction']['id']))->toBe([['Furniture', true, 90000]])->and(balanceOf($other))->toBe(410000);
});

it('pays all at once when every payment that is left waits to be confirmed', function () {
    $loan = ($this->add)(borrowed($this->account));
    Carbon::setTestNow('2026-05-15 10:00:00');
    foreach (['2026-04-15', '2026-05-15'] as $day) {
        Carbon::setTestNow("{$day} 10:00:00");
        ($this->daily)();
    }
    expect(array_column(array_column(($this->days)($loan['id']), 'transaction'), 'status'))->toBe(['pending', 'pending', 'pending'])
        ->and(($this->show)($loan['id'])['plan'])->toMatchArray(['left' => money(100000), 'to_settle' => money(102007)]);
    ($this->settle)($loan['id'])->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.plan.to_settle', money(0));
    $paid = ($this->days)($loan['id'])[0];
    // All of them were late, so their interest is owed.
    expect($paid['status'])->toBe('posted')->and(recordedIn($this->workspace, $paid['transaction']['id']))->toBe([['loan_paid_back_by_me', false, 100000], ['loan_interest', true, 2007]])
        ->and(balanceOf($this->account))->toBe(10000000 - 102007);
    ($this->client)()->postJson("/api/v1/transactions/{$paid['transaction']['id']}/void", ['reason' => 'x'])->assertOk();
    expect(array_column(($this->days)($loan['id']), 'status'))->toBe(['overdue', 'overdue', 'due'])->and(($this->show)($loan['id'])['status'])->toBe('active');
});

it('pays the fee of the bank too when instalments are paid at once', function () {
    $card = Accounts::make($this->workspace, ['type' => 'credit_card']);
    $item = ($this->add)(repeating($card, ['kind' => 'card_installment', 'amount' => money(1000), 'fee' => money(70), 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-15', 'total_occurrences' => 3]]));
    expect($item['plan'])->toMatchArray(['left' => money(3000), 'to_settle' => money(3070)]);
    ($this->settle)($item['id'])->assertOk();
    expect(balanceOf($card))->toBe(-3070)->and(recordedIn($this->workspace, ($this->days)($item['id'])[0]['transaction']['id']))->toBe([[null, true, 3000], ['bank_fees', true, 70]]);
});

it('settles nothing when a rule holds the payment back', function () {
    $loan = ($this->add)(borrowed($this->account));
    app(PostingRules::class)->register('approvals', HoldAllBack::class);
    ($this->settle)($loan['id'])->assertApiError(409, 'settlement_needs_approval');
    expect(paymentsOf($this->workspace, $loan['id'])[0][4])->toBe('open')->and(Tenants::within($this->workspace, fn () => Transaction::query()->pluck('status')->all()))->toBe(['pending']);
});

final class HoldAllBack implements PostingRule
{
    public function holdsBack(Transaction $transaction): bool
    {
        return true;
    }

    public function heldBack(Transaction $transaction): void {}
}

it('makes a plan anew while nothing happened to it, and not after', function () {
    $loan = ($this->add)(borrowed($this->account, ['schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-15', 'total_occurrences' => 3]]));
    $change = fn (array $body) => ($this->client)()->patchJson("/api/v1/scheduled-items/{$loan['id']}", $body)->assertContract();
    $change(['loan' => [...borrowed($this->account)['loan'], 'method' => 'flat']])->assertOk()->assertJsonPath('data.amount', money(34333));
    $change(['schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-20', 'total_occurrences' => 2]])->assertOk()->assertJsonPath('data.plan.count', 2);
    $change(['paid_before' => 2, 'title' => 'Car'])->assertOk()->assertJsonPath('data.plan.paid', 2);
    // 12% of 1,000.00 for a third of a year, and the last two of the four.
    expect(paymentsOf($this->workspace, $loan['id']))->toBe([['2026-04-20', 26000, 25000, 1000, 'open'], ['2026-05-20', 26000, 25000, 1000, 'open']]);

    $skipped = ($this->days)($loan['id'])[0]['id'];
    ($this->client)()->postJson("/api/v1/scheduled-occurrences/{$skipped}/skip")->assertOk();
    $change(['paid_before' => 0])->assertApiError(409, 'terms_are_fixed');
    $change(['title' => 'Still mine'])->assertOk()->assertJsonPath('data.plan.is_fixed', true);
    ($this->client)()->postJson("/api/v1/scheduled-occurrences/{$skipped}/reopen")->assertOk();
    $change(['paid_before' => 0])->assertOk()->assertJsonPath('data.plan.is_fixed', false);
    foreach (['kind' => 'installment', 'amount' => money(5), 'direction' => 'inflow'] as $field => $value) {
        $answer = $change([$field => $value]);
        $field === 'direction' ? $answer->assertOk()->assertJsonPath('data.direction', 'inflow') : $answer->assertValidationFailed([$field]);
    }
    $rent = repeatingItem($this->workspace, $this->account);
    ($this->client)()->patchJson("/api/v1/scheduled-items/{$rent->id}", ['kind' => 'installment'])->assertValidationFailed(['kind']);

    // One amount over another number of payments keeps the amount.
    $sofa = ($this->add)(repeating($this->account, ['kind' => 'installment', 'amount' => money(25000), 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-15', 'total_occurrences' => 4]]));
    $three = ($this->client)()->patchJson("/api/v1/scheduled-items/{$sofa['id']}", ['schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-15', 'total_occurrences' => 3]])->assertOk()->json('data');
    expect($three['plan']['total'])->toBe(money(100000))->and($three['amount'])->toBe(money(33333));
});

it('does not skip what is owed while it is paused', function () {
    $loan = ($this->add)(borrowed($this->account, ['schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-15', 'total_occurrences' => 3]]));
    ($this->client)()->postJson("/api/v1/scheduled-items/{$loan['id']}/pause")->assertOk();
    Carbon::setTestNow('2026-05-16 10:00:00');
    ($this->daily)();
    ($this->client)()->postJson("/api/v1/scheduled-items/{$loan['id']}/resume")->assertOk()->assertJsonPath('data.plan.left', money(100000));
    ($this->daily)();
    expect(array_map(fn (array $day) => [$day['status'], $day['transaction']], ($this->days)($loan['id'])))->toBe([['overdue', null], ['overdue', null], ['upcoming', null]]);
});

it('refuses terms that do not fit together', function (array $data, string $field) {
    $card = Accounts::make($this->workspace, ['type' => 'credit_card']);
    $account = isset($data['on_card']) ? $card : $this->account;
    unset($data['on_card']);
    $body = [...repeating($account, ['schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-01', 'total_occurrences' => 12]]), ...$data];
    ($this->client)()->postJson('/api/v1/scheduled-items', array_filter($body, fn ($value) => $value !== 'none'))->assertValidationFailed([$field])->assertContract();
})->with(function () {
    $loan = ['principal' => ['amount' => 100000, 'currency' => 'EGP'], 'annual_rate' => '12', 'method' => 'flat'];
    $endless = ['frequency' => 'monthly', 'starts_on' => '2026-04-01'];

    return [
        'a loan without terms' => [['kind' => 'loan', 'amount' => 'none'], 'loan'],
        'a loan with a payment' => [['kind' => 'loan', 'loan' => $loan], 'amount'],
        'half a loan' => [['kind' => 'loan', 'amount' => 'none', 'loan' => ['annual_rate' => '5']], 'loan.principal'],
        'a loan in dollars' => [['kind' => 'loan', 'amount' => 'none', 'loan' => [...$loan, 'principal' => ['amount' => 5000, 'currency' => 'USD']]], 'loan.principal'],
        'a rate that is a number' => [['kind' => 'loan', 'amount' => 'none', 'loan' => [...$loan, 'annual_rate' => 12.5]], 'loan.annual_rate'],
        'a rate below zero' => [['kind' => 'loan', 'amount' => 'none', 'loan' => [...$loan, 'annual_rate' => '-1']], 'loan.annual_rate'],
        'a rate beyond reason' => [['kind' => 'loan', 'amount' => 'none', 'loan' => [...$loan, 'annual_rate' => '999', 'method' => 'reducing'], 'schedule' => [...$endless, 'total_occurrences' => 600]], 'loan.annual_rate'],
        'less than one piastre each' => [['kind' => 'loan', 'amount' => 'none', 'loan' => [...$loan, 'principal' => ['amount' => 11, 'currency' => 'EGP']]], 'loan.principal'],
        'a loan without an end' => [['kind' => 'loan', 'amount' => 'none', 'loan' => $loan, 'schedule' => $endless], 'schedule.total_occurrences'],
        'too many payments' => [['kind' => 'installment', 'paid_before' => 1, 'schedule' => [...$endless, 'total_occurrences' => 600]], 'schedule.total_occurrences'],
        'terms of a loan for the rent' => [['loan' => $loan], 'loan'],
        'payments of the rent before' => [['paid_before' => 2], 'paid_before'],
        'an income that goes out' => [['kind' => 'salary', 'direction' => 'outflow'], 'direction'],
        'a loan in a category' => [['kind' => 'loan', 'amount' => 'none', 'loan' => $loan, 'category_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'category_id'],
        'a gameya without a turn' => [['kind' => 'gameya'], 'turn'],
        'a turn after the last' => [['kind' => 'gameya', 'turn' => 13], 'turn'],
        'instalments of a card on a bank account' => [['kind' => 'card_installment'], 'account_id'],
        'a fee that was paid before' => [['kind' => 'card_installment', 'on_card' => true, 'paid_before' => 1, 'fee' => ['amount' => 5, 'currency' => 'EGP']], 'fee'],
        'instalments without an amount' => [['kind' => 'installment', 'amount' => 'none'], 'amount'],
        'a rent without an amount' => [['amount' => 'none'], 'amount'],
        'more than fits' => [['kind' => 'installment', 'amount' => ['amount' => Transaction::MAX_AMOUNT, 'currency' => 'EGP']], 'amount'],
    ];
});

it('keeps the plan of a private account from everybody else', function () {
    $member = Tenants::member($this->workspace);
    $manager = Tenants::member($this->workspace, 'admin');
    $mine = Accounts::make($this->workspace, ['name' => 'Mine', 'visibility' => 'private', 'type' => 'credit_card'], as: $member);
    $loan = ($this->add)(borrowed($mine, ['title' => 'Secret loan']), $member);
    ($this->add)(['kind' => 'card_installment', 'title' => 'Secret fridge', 'amount' => money(700), 'account_id' => $mine->id, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-15', 'total_occurrences' => 2]], $member);
    $gameya = ($this->add)(repeating($mine, ['kind' => 'gameya', 'title' => 'Secret gameya', 'turn' => 1, 'posting_mode' => 'auto', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-03-15', 'total_occurrences' => 2]]), $member);

    foreach ([$this->owner, $manager] as $other) {
        ($this->client)($other)->getJson("/api/v1/scheduled-items/{$loan['id']}")->assertNotFound();
        ($this->settle)($loan['id'], user: $other)->assertNotFound();
        expect(($this->client)($other)->getJson('/api/v1/scheduled-items')->json('data'))->toBe([])
            ->and(Tenants::within($this->workspace, fn () => app(OpenDebt::class)->of($other->id), as: $other))->toBe([]);
    }
    ($this->settle)($loan['id'], user: $member)->assertOk();
    // The first use of each category, and everything else: nothing says who it was.
    $log = ($this->client)()->getJson('/api/v1/activity?limit=100')->assertOk()->json('data');
    expect(array_filter(['Secret', $member->name, $loan['id'], $gameya['id']], fn (string $word) => str_contains(json_encode($log), $word)))->toBe([])
        ->and(collect($log)->pluck('user.id')->filter()->unique()->all())->not->toContain($member->id);

    // Of a shared plan that was paid from a private account the others learn that it is paid. A payment of it waited in the shared account.
    $shared = ($this->add)(repeating($this->account, ['kind' => 'installment', 'title' => 'Sofa', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-03-15', 'total_occurrences' => 2]]), $manager);
    $waits = ($this->days)($shared['id'])[0]['transaction']['id'];
    $seen = collect(($this->client)()->getJson('/api/v1/activity?limit=100')->json('data'))->pluck('id');
    ($this->settle)($shared['id'], ['account_id' => $mine->id], $member)->assertApiError(403, 'forbidden');
    $admin = Tenants::member($this->workspace, 'admin');
    $theirs = Accounts::make($this->workspace, ['name' => 'Theirs', 'visibility' => 'private'], 50000000, $admin);
    ($this->settle)($shared['id'], ['account_id' => $theirs->id], $admin)->assertOk();
    $entries = collect(($this->client)()->getJson('/api/v1/activity?limit=100')->assertOk()->json('data'))->whereNotIn('id', $seen);
    expect($entries->pluck('action')->sort()->values()->all())->toBe(['scheduled_item.settled_early', 'transaction.voided'])
        ->and($entries->firstWhere('action', 'transaction.voided')['subject_id'])->toBe($waits)
        ->and(array_filter([$admin->name, $admin->id, $theirs->id], fn (string $word) => str_contains(json_encode($entries), $word)))->toBe([])->and($entries->pluck('user')->filter()->all())->toBe([])
        ->and(($this->days)($shared['id'])[0])->toMatchArray(['status' => 'posted', 'transaction' => null, 'transaction_is_hidden' => true]);
});

it('makes its categories when it is switched on, and not when somebody first uses one', function () {
    $keys = fn (): array => Tenants::within($this->workspace, fn () => Category::query()->whereNotNull('system_key')->orderBy('system_key')->pluck('system_key')->all());
    Features::enable($this->workspace, 'scheduled');
    $before = $keys();
    expect($before)->toContain('gameya_paid', 'gameya_received', 'loan_interest_earned', 'loan_paid_back_by_me', 'loan_paid_back_to_me');
    $mine = Accounts::make($this->workspace, ['visibility' => 'private']);
    foreach (['outflow', 'inflow'] as $direction) {
        ($this->confirm)(($this->days)(($this->add)(borrowed($mine, ['direction' => $direction]))['id'])[0]['id'])->assertOk();
    }
    ($this->add)(repeating($mine, ['kind' => 'gameya', 'turn' => 1, 'posting_mode' => 'auto', 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-03-15', 'total_occurrences' => 2]]));
    expect($keys())->toBe($before);

    // One that had the module before gets them from the daily job.
    Tenants::within($this->workspace, fn () => DB::table('categories')->where('workspace_id', $this->workspace->id)->where('system_key', 'gameya_paid')->update(['system_key' => null]));
    expect($keys())->not->toBe($before);
    ($this->daily)();
    expect($keys())->toBe($before);
});

it('belongs to its workspace, and a viewer changes nothing', function () {
    $loan = ($this->add)(borrowed($this->account));
    $stranger = Tenants::workspace();
    ($this->client)($stranger->owner, $stranger)->postJson("/api/v1/scheduled-items/{$loan['id']}/early-settle")->assertNotFound();
    ($this->client)(Tenants::member($this->workspace, 'viewer'))->postJson("/api/v1/scheduled-items/{$loan['id']}/early-settle")->assertApiError(403, 'forbidden');
    ($this->client)(Tenants::member($this->workspace))->postJson("/api/v1/scheduled-items/{$loan['id']}/early-settle")->assertApiError(403, 'forbidden');
    // Sent twice, paid once.
    $client = ($this->client)()->withHeader('Idempotency-Key', 'once');
    foreach ([1, 2] as $time) {
        $client->postJson("/api/v1/scheduled-items/{$loan['id']}/early-settle")->assertOk()->assertJsonPath('data.status', 'completed');
    }
    expect(balanceOf($this->account))->toBe(9899000);
});

it('says what is owed', function () {
    $card = Accounts::make($this->workspace, ['type' => 'credit_card']);
    $loan = ($this->add)(borrowed($this->account));
    $sofa = ($this->add)(repeating($card, ['kind' => 'card_installment', 'amount' => money(100), 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-01', 'total_occurrences' => 2]]));
    ($this->add)(repeating($this->account, ['kind' => 'gameya', 'turn' => 1, 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-01', 'total_occurrences' => 2]]));
    repeatingItem($this->workspace, $this->account);
    $debts = fn () => array_map(fn (array $debt) => [$debt['item']->id, $debt['left'], $debt['next_on'], $debt['next_amount'], $debt['last_on'], $debt['payments']], Tenants::within($this->workspace, fn () => app(OpenDebt::class)->of($this->owner->id)));
    expect($debts())->toBe([[$sofa['id'], 200, '2026-04-01', 100, '2026-05-01', 2], [$loan['id'], 100000, '2026-03-15', 34002, '2026-05-15', 3]]);
    ($this->confirm)(($this->days)($loan['id'])[0]['id'])->assertOk();
    ($this->settle)($sofa['id'])->assertOk();
    expect($debts())->toBe([[$loan['id'], 66998, '2026-04-15', 34002, '2026-05-15', 2]]);
    expect(($this->client)()->getJson("/api/v1/scheduled-items?filter[kind]=loan&filter[account_id]={$this->account->id}")->assertOk()->json('data.*.id'))->toBe([$loan['id']])
        ->and(($this->client)()->getJson("/api/v1/scheduled-items?filter[kind]=loan&filter[account_id]={$card->id}")->assertOk()->json('data'))->toBe([]);
});

it('writes the days of a long loan at once', function () {
    $loan = ($this->add)(borrowed($this->account, ['loan' => ['principal' => money(50000000), 'annual_rate' => '18.5', 'method' => 'reducing'], 'schedule' => ['frequency' => 'monthly', 'starts_on' => '2026-04-30', 'total_occurrences' => 240]]));
    expect($loan['plan'])->toMatchArray(['count' => 240, 'left' => money(50000000)])->and($loan['plan']['loan']['annual_rate'])->toBe('18.5')
        ->and(Tenants::within($this->workspace, fn () => ScheduledItem::query()->sole()->occurrences()->count()))->toBe(240)
        ->and(Tenants::within($this->workspace, fn () => ScheduledOccurrence::query()->max('due_on')))->toBe('2046-03-30');
});
