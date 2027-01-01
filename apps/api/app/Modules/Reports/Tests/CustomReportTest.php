<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Departments\Models\Department;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Reports\Support\CustomQuestion;
use App\Modules\Reports\Support\CustomReport;
use App\Modules\Reports\Support\Period;
use App\Modules\Reports\Support\ReportGroup;
use App\Modules\Reports\Support\ReportGroups;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\TransactionLine;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    $this->cash = Accounts::make($this->workspace, ['name' => 'Cash']);
    $this->bank = Accounts::make($this->workspace, ['name' => 'Bank']);
    $this->food = categoryOf($this->workspace);
    $this->out = categoryOf($this->workspace, 'Restaurants', parent: $this->food);
    $this->rent = categoryOf($this->workspace, 'Rent');
    $this->salary = categoryOf($this->workspace, 'Pay', 'income');
    [$this->trip, $this->work] = [tagOf($this->workspace, 'trip'), tagOf($this->workspace, 'work')];
    $this->mona = contactOf($this->workspace, 'Mona');
    $this->spend = fn (int $amount, string $day, array $data = [], $account = null) => Transactions::expense($this->workspace, $account ?? $this->cash, $amount, ['occurred_on' => $day, ...$data]);

    ($this->spend)(900, '2026-01-31', ['lines' => [['category_id' => $this->food->id, 'amount' => Money::of(600, 'EGP')], ['category_id' => $this->rent->id, 'amount' => Money::of(300, 'EGP')]], 'tag_ids' => [$this->trip->id, $this->work->id]]);
    ($this->spend)(400, '2026-02-01', ['lines' => [['category_id' => $this->out->id]], 'contact_id' => $this->mona->id, 'tag_ids' => [$this->trip->id]], $this->bank);
    ($this->spend)(50, '2026-03-02');
    ($this->spend)(7777, '2026-03-02', ['status' => 'draft']);
    Transactions::income($this->workspace, $this->bank, 5000, ['occurred_on' => '2026-02-20', 'lines' => [['category_id' => $this->salary->id]], 'contact_id' => $this->mona->id]);
    Transactions::transfer($this->workspace, $this->bank, $this->cash, 3000, ['occurred_on' => '2026-02-21']);
    $this->lent = handedOver($this->workspace);
    $this->borrowed = handedOver($this->workspace, 'test_borrowed');
    ($this->spend)(800, '2026-02-10', ['lines' => [['category_id' => $this->lent->id]]]);
    Transactions::income($this->workspace, $this->bank, 250, ['occurred_on' => '2026-02-11', 'lines' => [['category_id' => $this->borrowed->id]]]);
    $this->quarter = ['from' => '2026-01-15', 'to' => '2026-03-31'];
});

it('groups spending and income by anything', function () {
    $ask = fn (string $show, string $by, array $more = []) => customReport($this, $this->workspace, $this->owner, ['show' => $show, 'by' => $by, ...$this->quarter, ...$more]);

    $spending = $ask('spending', 'category');
    expect(customEntries($spending))->toBe(['Food' => 1000, 'Rent' => 300, 'No category' => 50])
        ->and($spending)->toMatchArray(['period' => $this->quarter, 'show' => 'spending', 'by' => ['key' => 'category', 'name' => 'Category'], 'is_overlapping' => false])
        ->and($spending['total'])->toBe(['amount' => money(1350), 'income' => null, 'expense' => null])
        ->and($spending['entries'][0])->toBe(['type' => 'record', 'id' => $this->food->id, 'name' => 'Food', 'period' => null, 'amount' => money(1000), 'income' => null, 'expense' => null, 'share' => 7407])
        ->and($spending['entries'][2]['type'])->toBe('none')
        ->and($spending['not_counted'])->toBe([['name' => $this->lent->name, 'direction' => 'out', 'amount' => money(800)], ['name' => $this->borrowed->name, 'direction' => 'in', 'amount' => money(250)]])
        ->and(customEntries($ask('spending', 'contact')))->toBe(['No contact' => 950, 'Mona' => 400])
        ->and(customEntries($ask('spending', 'account')))->toBe(['Cash' => 950, 'Bank' => 400])
        ->and(customEntries($ask('income', 'account')))->toBe(['Bank' => 5000])
        ->and(customEntries($ask('income', 'category')))->toBe(['Pay' => 5000]);

    // In both of its tags, and once in the total.
    $tags = $ask('spending', 'tag');
    expect(customEntries($tags))->toBe(['trip' => 1300, 'work' => 900, 'No tag' => 50])->and($tags['total']['amount'])->toBe(money(1350))->and($tags['is_overlapping'])->toBeTrue();

    $months = $ask('flow', 'month');
    expect($months['total'])->toBe(['amount' => money(3650), 'income' => money(5000), 'expense' => money(1350)])
        ->and(array_map(fn (array $month): array => [$month['type'], $month['name'], $month['period'], ...amountsOf(Arr::only($month, ['income', 'expense', 'amount'])), $month['share']], $months['entries']))->toBe([
            ['month', 'January 2026', ['from' => '2026-01-15', 'to' => '2026-01-31'], 'amount' => -900, 'income' => 0, 'expense' => 900, null],
            ['month', 'February 2026', ['from' => '2026-02-01', 'to' => '2026-02-28'], 'amount' => 4600, 'income' => 5000, 'expense' => 400, null],
            ['month', 'March 2026', ['from' => '2026-03-01', 'to' => '2026-03-31'], 'amount' => -50, 'income' => 0, 'expense' => 50, null],
        ])
        ->and(customEntries($ask('flow', 'contact')))->toBe(['Mona' => 4600, 'No contact' => -950]);

    // Without days it is this month, as the other reports are.
    expect(customReport($this, $this->workspace, $this->owner, ['show' => 'spending', 'by' => 'category'])['period'])->toBe(['from' => '2026-03-01', 'to' => '2026-03-31']);
    // The words are in the language of the request.
    Tenants::as($this, $this->owner, $this->workspace)->postJson('/api/v1/reports/custom', ['show' => 'spending', 'by' => 'month', ...$this->quarter], ['Accept-Language' => 'ar'])
        ->assertJsonPath('data.by.name', 'الشهر')->assertJsonPath('data.entries.0.name', 'يناير 2026');
});

it('says what the other reports say for the same question', function () {
    foreach ([[], ['account_id' => $this->cash->id], ['contact_id' => $this->mona->id], ['tag_id' => $this->trip->id], ['category_id' => $this->food->id], ['category_id' => $this->lent->id]] as $filter) {
        $query = [...$this->quarter, 'filter' => $filter];
        $ask = fn (string $show, string $by) => customReport($this, $this->workspace, $this->owner, ['show' => $show, 'by' => $by, ...$query]);

        $byCategory = reportFor($this, $this->workspace, $this->owner, 'by-category', [...$query, 'type' => 'expense']);
        $mine = $ask('spending', 'category');
        expect($mine['total']['amount'])->toBe($byCategory['total'])
            ->and(array_map(fn (array $entry): array => [$entry['id'], $entry['amount'], $entry['share']], $mine['entries']))->toBe(array_map(fn (array $entry): array => [$entry['category']['id'] ?? null, $entry['amount'], $entry['share']], $byCategory['categories']));

        $trend = reportFor($this, $this->workspace, $this->owner, 'trend', $query);
        $flow = $ask('flow', 'month');
        expect(array_map(fn (array $entry): array => [$entry['period']['from'], $entry['period']['to'], $entry['income'], $entry['expense'], $entry['amount']], $flow['entries']))
            ->toBe(array_map(fn (array $bucket): array => [$bucket['from'], $bucket['to'], $bucket['income'], $bucket['expense'], $bucket['net']], $trend['buckets']));
        foreach (['category', 'month', 'contact', 'account', 'tag'] as $by) {
            $total = $ask('flow', $by)['total'];
            expect([$total['income'], $total['expense'], $total['amount']])->toBe(array_values($trend['totals']));
        }

        if (array_diff_key($filter, ['account_id' => 1]) === []) {
            $cash = reportFor($this, $this->workspace, $this->owner, 'cash-flow', $query)['totals'];
            $handed = collect($flow['not_counted'])->groupBy('direction')->map(fn ($all) => $all->sum('amount.amount'));
            expect([$handed['in'] ?? 0, $handed['out'] ?? 0])->toBe([$cash['loans_in']['amount'], $cash['loans_out']['amount']]);
        }
    }
});

it('takes a group from another module, and keeps back the names a member may not see', function () {
    $ids = Tenants::within($this->workspace, fn () => array_map(fn (string $name) => Department::query()->forceCreate(['name' => $name])->id, ['Design', 'Sales', 'Hidden']));
    Tenants::within($this->workspace, fn () => TransactionLine::query()->orderBy('id')->where(fn ($lines) => $lines->whereNull('category_id')->orWhereNotIn('category_id', [$this->lent->id, $this->borrowed->id]))->get()
        ->each(fn (TransactionLine $line, int $at) => TransactionLine::query()->whereKey($line->id)->update(['department_id' => $ids[$at % 3]])));
    app(ReportGroups::class)->register(new ReportGroup('test_team', 'reports::custom.groups.tag', 'reports::custom.none.tag', 'transaction_lines.department_id',
        fn (array $asked): array => array_intersect_key([$ids[0] => 'Design', $ids[1] => 'Sales'], array_flip($asked)), ['budgets.view'], 'budgets'));
    $groups = fn ($user) => Tenants::as($this, $user, $this->workspace)->getJson('/api/v1/reports/groups')->assertOk()->assertContract()->json('data.*.key');
    $question = ['show' => 'spending', 'by' => 'test_team', ...$this->quarter];

    // Its module is off.
    Features::disable($this->workspace, 'budgets');
    expect($groups($this->owner))->not->toContain('test_team');
    Tenants::as($this, $this->owner, $this->workspace)->postJson('/api/v1/reports/custom', $question)->assertApiError(403, 'module_disabled')->assertContract();

    Features::enable($this->workspace, 'budgets');
    expect($groups($this->owner))->toContain('test_team');
    $report = customReport($this, $this->workspace, $this->owner, $question);
    expect(array_column($report['entries'], 'type'))->toBe(['record', 'record', 'others'])
        ->and(array_last($report['entries']))->toMatchArray(['name' => 'Others', 'id' => null])
        ->and(json_encode($report))->not->toContain($ids[2])
        ->and(array_sum(customEntries($report)))->toBe($report['total']['amount']['amount'])->toBe(1350);

    $reader = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Reader', ['reports.view']));
    expect($groups($reader))->toBe(['category', 'month']);
    foreach (['test_team', 'contact', 'account', 'tag'] as $by) {
        Tenants::as($this, $reader, $this->workspace)->postJson('/api/v1/reports/custom', [...$question, 'by' => $by])->assertApiError(403, 'forbidden');
    }
    expect(customReport($this, $this->workspace, $reader, [...$question, 'by' => 'category'])['total']['amount'])->toBe(money(1350));
});

it('puts what is beyond the longest list in one line', function () {
    $report = Tenants::within($this->workspace, fn () => app(CustomReport::class)->of(new CustomQuestion('spending', 'category', new Period(...array_values($this->quarter))), 1), as: $this->owner);
    expect(array_map(fn (array $entry): array => [$entry['type'], $entry['amount']->amount], $report['entries']))->toBe([['record', 1000], ['others', 350]]);
});

it('refuses a question that makes no sense', function () {
    $ask = fn (array $question, $user = null, $workspace = null) => Tenants::as($this, $user ?? $this->owner, $workspace ?? $this->workspace)->postJson('/api/v1/reports/custom', $question);
    $good = ['show' => 'spending', 'by' => 'category'];
    $ask([])->assertValidationFailed(['show', 'by'])->assertContract();
    $ask(['show' => 'all', 'by' => 'mood'])->assertValidationFailed(['show', 'by']);
    $ask([...$good, 'from' => '2026-01-01'])->assertValidationFailed(['to']);
    $ask([...$good, 'from' => '2026-02-01', 'to' => '2026-01-01'])->assertValidationFailed(['to']);
    $ask([...$good, 'from' => '2020-01-01', 'to' => '2026-01-01'])->assertValidationFailed(['to']);
    $ask([...$good, 'filter' => ['type' => 'income']])->assertValidationFailed(['filter.type']);
    $ask([...$good, 'filter' => ['category_id' => $this->salary->id]])->assertValidationFailed(['filter.category_id']);
    $other = Tenants::workspace();
    foreach (['account_id' => Accounts::make($other), 'contact_id' => contactOf($other), 'tag_id' => tagOf($other, 'x'), 'category_id' => categoryOf($other)] as $filter => $theirs) {
        $ask([...$good, 'filter' => [$filter => $theirs->id]])->assertValidationFailed(["filter.{$filter}"]);
    }

    $ask($good, $other->owner)->assertApiError(403, 'workspace_forbidden');
    expect(customReport($this, $other, $other->owner, [...$good, ...$this->quarter])['entries'])->toBe([]);
    $blind = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Blind', ['accounts.view']));
    $ask($good, $blind)->assertApiError(403, 'forbidden');
    Tenants::as($this, $blind, $this->workspace)->getJson('/api/v1/reports/groups')->assertApiError(403, 'forbidden');
    expect(customEntries(customReport($this, $this->workspace, Tenants::member($this->workspace, Role::VIEWER), [...$good, ...$this->quarter])))->toBe(['Food' => 1000, 'Rent' => 300, 'No category' => 50]);
});

it('says nothing of what somebody records in private, in the report and in every file', function () {
    $member = Tenants::member($this->workspace);
    $everybodyElse = everybodyElse($this->workspace);
    $answers = function () use ($everybodyElse): array {
        $answers = [];
        foreach ($everybodyElse as $who => $user) {
            foreach (['category', 'month', 'contact', 'account', 'tag'] as $by) {
                $answers["{$who} {$by}"] = customReport($this, $this->workspace, $user, $question = ['show' => 'flow', 'by' => $by, ...$this->quarter]);
                $answers["{$who} {$by} csv"] = reportFileFor($this, $this->workspace, $user, [...$question, 'format' => 'csv']);
                $answers["{$who} {$by} xlsx"] = reportSheet(reportFileFor($this, $this->workspace, $user, [...$question, 'format' => 'xlsx']));
            }
        }

        return $answers;
    };
    config(['reports.exports.per_hour' => 100, 'reports.exports.per_day' => 1000]);
    $before = $answers();

    $secret = Accounts::make($this->workspace, ['visibility' => 'private', 'name' => 'Secret'], 100000, $member);
    foreach ([$this->food->id, $this->lent->id] as $category) {
        Transactions::expense($this->workspace, $secret, 111, ['occurred_on' => '2026-02-02', 'contact_id' => $this->mona->id, 'tag_ids' => [$this->trip->id], 'lines' => [['category_id' => $category]]], $member);
    }
    expect($answers())->toBe($before)
        ->and(customEntries(customReport($this, $this->workspace, $member, ['show' => 'spending', 'by' => 'account', ...$this->quarter])))->toHaveKey('Secret', 111)
        ->and(reportFileFor($this, $this->workspace, $member, ['show' => 'spending', 'by' => 'account', ...$this->quarter, 'format' => 'csv']))->toContain('Secret,1.11');
    Tenants::as($this, $this->owner, $this->workspace)->postJson('/api/v1/reports/custom', ['show' => 'spending', 'by' => 'category', 'filter' => ['account_id' => $secret->id]])->assertValidationFailed(['filter.account_id']);
});
