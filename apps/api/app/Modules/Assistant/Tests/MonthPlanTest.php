<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Support\SpokenMoney;
use App\Modules\Assistant\Support\CurrencyWords;
use App\Modules\Assistant\Support\Figures;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\InsightInstructions;
use App\Modules\Assistant\Support\ModelView;
use App\Modules\Assistant\Support\MonthFacts;
use App\Modules\Auth\Models\User;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;

require_once __DIR__.'/WorkHelpers.php';
require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

// What Claude is told of budgets and goals when it looks at a month.
beforeEach(function () {
    $this->travelTo('2027-01-10 12:00:00');
    working($this);
    Features::enable($this->workspace, 'budgets', 'goals');
    $this->raw = fn (string $month = '2027-01', ?User $as = null): array => Tenants::within($this->workspace, fn () => app(MonthFacts::class)->of(InnerApi::for($as ?? $this->owner, $this->workspace), $month), $as ?? $this->owner);
    $this->facts = fn (string $month = '2027-01', ?User $as = null): array => app(ModelView::class)->of(($this->raw)($month, $as));
});

it('tells how the month stands against its limits, each member their own', function () {
    [$food, $rent] = [categoryOf($this->workspace, 'Groceries'), categoryOf($this->workspace, 'Flat')];
    api($this)->putJson('/api/v1/workspace/budget-mode', ['mode' => 'category_limit'])->assertOk();
    made($this, 'budgets', ['scope_type' => 'category', 'scope_id' => $rent->id, 'amount' => egp(500000)]);
    made($this, 'budgets', ['scope_type' => 'category', 'scope_id' => $food->id, 'amount' => egp(300000)]);
    $project = projectFor($this);
    made($this, 'budgets', ['scope_type' => 'project', 'scope_id' => $project['id'], 'amount' => egp(1000)]);
    $private = Accounts::make($this->workspace, ['visibility' => 'private', 'currency' => 'EGP'], 1000000);
    Transactions::expense($this->workspace, $private, 312050, ['lines' => [['category_id' => $food->id]]]);

    $budgets = ($this->facts)()['budgets'];
    expect($budgets)->toMatchArray(['way' => 'category_limit', 'in_all' => ['planned' => '8000.00 EGP', 'spent' => '3120.50 EGP', 'left' => '4879.50 EGP', 'used' => '39%']])
        ->and($budgets['categories'])->toBe([
            ['name' => 'Groceries', 'planned' => '3000.00 EGP', 'spent' => '3120.50 EGP', 'over_by' => '120.50 EGP', 'used' => '104%'],
            ['name' => 'Flat', 'planned' => '5000.00 EGP', 'spent' => '0.00 EGP', 'left' => '5000.00 EGP', 'used' => '0%'],
        ])
        ->and($budgets['projects'][0])->toMatchArray(['name' => 'Website', 'planned' => '10.00 EGP'])
        ->and(json_encode($budgets))->not->toContain($food->id)->not->toContain($project['id']);
    $figures = new Figures(($this->raw)(), app(SpokenMoney::class), app(CurrencyWords::class));
    expect($figures->allow('Groceries went over by 120.50 pounds, at 104% of the plan.'))->toBeTrue()->and($figures->allow('Groceries went over by 120.'))->toBeFalse();

    $other = Tenants::member($this->workspace, Role::VIEWER);
    expect(($this->facts)(as: $other)['budgets']['categories'][0]['spent'])->toBe('0.00 EGP')
        // Nothing was planned then, and the project had no budget.
        ->and(($this->facts)('2026-12'))->not->toHaveKey('budgets');

    Features::disable($this->workspace, 'budgets');
    expect(($this->facts)())->not->toHaveKey('budgets')->and(InsightInstructions::SYSTEM)->toContain('`over_by`');
});

it('keeps money of other months apart from the plan of this one', function () {
    $food = categoryOf($this->workspace, 'Groceries');
    $project = projectFor($this);
    made($this, 'budgets', ['scope_type' => 'project', 'scope_id' => $project['id'], 'amount' => egp(1000), 'period' => 'total', 'starts_on' => '2027-01-01', 'ends_on' => '2027-06-30']);
    Transactions::expense($this->workspace, $this->cash, 5000, ['lines' => [['project_id' => $project['id']]]]);
    // It is about more than a month, and all there is.
    expect(($this->facts)())->not->toHaveKey('budgets')->and(toldClaude($this, 'list_budgets')['projects'])->toHaveCount(1);

    api($this)->putJson('/api/v1/workspace/budget-mode', ['mode' => 'category_limit'])->assertOk();
    made($this, 'budgets', ['scope_type' => 'category', 'scope_id' => $food->id, 'amount' => egp(10000), 'rollover' => true]);
    Transactions::expense($this->workspace, $this->cash, 15000, ['lines' => [['category_id' => $food->id]]]);
    $this->travelTo('2027-02-10 12:00:00');
    Transactions::expense($this->workspace, $this->cash, 7000, ['occurred_on' => '2027-02-02', 'lines' => [['category_id' => $food->id]]]);

    $budgets = ($this->facts)('2027-02')['budgets'];
    // Less than planned was spent, and yet it is over.
    expect($budgets['projects'] ?? [])->toBe([])
        ->and($budgets['categories'])->toBe([['name' => 'Groceries', 'planned' => '100.00 EGP', 'from_the_month_before' => '-50.00 EGP', 'spent' => '70.00 EGP', 'over_by' => '20.00 EGP', 'used' => '140%']])
        ->and(InsightInstructions::SYSTEM)->toContain('`from_the_month_before`')->not->toContain('more was spent than planned');
});

it('tells how envelopes and parts of the income stand', function () {
    $food = categoryOf($this->workspace, 'Groceries');
    Transactions::income($this->workspace, $this->cash, 1000000, ['occurred_on' => '2027-01-02']);
    Transactions::expense($this->workspace, $this->cash, 1000, ['occurred_on' => '2027-01-02']);
    api($this)->putJson('/api/v1/workspace/budget-mode', ['mode' => 'envelope'])->assertOk();
    api($this)->putJson('/api/v1/envelopes', ['envelopes' => [['category_id' => $food->id, 'amount' => egp(400000)]]])->assertOk();
    expect(($this->facts)()['budgets'])->toMatchArray(['way' => 'envelope', 'received' => '10000.00 EGP', 'put_in_envelopes' => '4000.00 EGP', 'still_to_share_out' => '6000.00 EGP', 'spent_without_an_envelope' => '10.00 EGP',
        'categories' => [['name' => 'Groceries', 'planned' => '4000.00 EGP', 'spent' => '0.00 EGP', 'left' => '4000.00 EGP', 'used' => '0%']]]);

    $goal = made($this, 'goals', ['name' => 'Car', 'target' => egp(1000000)]);
    made($this, "goals/{$goal['id']}/contributions", ['amount' => egp(250000)]);
    api($this)->putJson('/api/v1/workspace/budget-mode', ['mode' => 'percentage', 'targets' => ['needs' => 50, 'wants' => 30, 'savings' => 20]])->assertOk();
    $parts = ($this->facts)()['budgets']['parts_of_the_income'];
    expect($parts['needs'])->toBe(['part' => '50%', 'planned' => '5000.00 EGP', 'spent' => '0.00 EGP', 'left' => '5000.00 EGP'])
        ->and($parts['savings'])->toBe(['part' => '20%', 'planned' => '2000.00 EGP', 'put_aside_or_spent' => '2500.00 EGP', 'more_than_planned' => '500.00 EGP'])
        ->and($parts['spent_in_none_of_them'])->toBe('10.00 EGP');
});

it('tells what was put aside in the month, and how far each goal is', function () {
    $goal = made($this, 'goals', ['name' => 'Car', 'target' => egp(1000000), 'target_on' => '2027-02-01']);
    foreach (['2026-10-31' => 1000, '2026-11-01' => 2000, '2026-11-30' => 3000, '2027-01-02' => 4000, '2027-01-03' => 5000] as $day => $amount) {
        made($this, "goals/{$goal['id']}/contributions", ['amount' => egp($amount), 'contributed_on' => $day]);
    }
    // What was cancelled does not count.
    $gone = Transactions::income($this->workspace, $this->cash, 7000);
    made($this, "goals/{$goal['id']}/contributions", ['amount' => egp(7000), 'transaction_id' => $gone->id]);
    api($this)->postJson("/api/v1/transactions/{$gone->id}/void", ['reason' => 'A slip'])->assertOk();
    made($this, 'goals', ['name' => 'Trip', 'target' => egp(100)]);

    $goals = ($this->facts)()['goals'];
    expect($goals[0])->toBe(['name' => 'Car', 'put_aside' => '90.00 EGP', 'today' => ['target' => '10000.00 EGP', 'saved' => '150.00 EGP', 'still_to_save' => '9850.00 EGP', 'part_saved' => '1%', 'is_reached' => false, 'needed_on' => '2027-02-01', 'needed_each_month' => '4925.00 EGP']])
        ->and($goals[1])->toMatchArray(['name' => 'Trip', 'put_aside' => '0.00 EGP'])
        ->and(($this->facts)('2026-11')['goals'])->toBe([['name' => 'Car', 'put_aside' => '50.00 EGP']])
        ->and(($this->facts)('2026-09'))->not->toHaveKey('goals');
    Features::disable($this->workspace, 'goals');
    expect(($this->facts)())->not->toHaveKey('goals');
});
