<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Contracts\ContractRepository;
use App\Modules\Kernel\Contracts\SchemaValidator;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-31 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->account = Accounts::make($this->workspace);
    $this->widget = function (string $key, string $schema, $user = null): array {
        $data = widgetFor($this, $this->workspace, $user ?? $this->workspace->owner, $key);
        expect((new SchemaValidator(app(ContractRepository::class)))->validate(json_decode(json_encode($data)), ['$ref' => "#/components/schemas/{$schema}"]))->toBe([]);

        return $data;
    };
});

it('sums up the month until today, beside the month before until the same day', function () {
    foreach (['2026-01-31' => 1, '2026-02-01' => 20, '2026-02-28' => 300, '2026-03-01' => 4000, '2026-03-31' => 50000] as $day => $amount) {
        Transactions::expense($this->workspace, $this->account, $amount, ['occurred_on' => $day]);
        Transactions::income($this->workspace, $this->account, 2 * $amount, ['occurred_on' => $day]);
    }
    expect(($this->widget)('month_summary', 'MonthSummaryWidget'))->toBe([
        'period' => ['from' => '2026-03-01', 'to' => '2026-03-31'], 'income' => money(108000), 'expense' => money(54000), 'net' => money(54000),
        'previous' => ['period' => ['from' => '2026-02-01', 'to' => '2026-02-28'], 'income' => money(640), 'expense' => money(320), 'net' => money(320)],
    ]);
    // The first of April in Cairo, still March in London.
    Carbon::setTestNow('2026-03-31 22:30:00');
    expect(($this->widget)('month_summary', 'MonthSummaryWidget'))->toMatchArray(['period' => ['from' => '2026-04-01', 'to' => '2026-04-01'], 'income' => money(0)])
        ->and(($this->widget)('month_summary', 'MonthSummaryWidget')['previous'])->toMatchArray(['period' => ['from' => '2026-03-01', 'to' => '2026-03-01'], 'expense' => money(4000)]);
});

it('shows the five biggest categories and the rest', function () {
    expect(($this->widget)('top_categories', 'TopCategoriesWidget'))->toBe(['period' => ['from' => '2026-03-01', 'to' => '2026-03-31'], 'total' => money(0), 'categories' => [], 'rest' => null]);
    foreach ([500, 400, 300, 200] as $i => $amount) {
        Transactions::expense($this->workspace, $this->account, $amount, ['lines' => [['category_id' => categoryOf($this->workspace, "C{$i}")->id]]]);
    }
    Transactions::expense($this->workspace, $this->account, 350);
    expect(($this->widget)('top_categories', 'TopCategoriesWidget'))->toMatchArray(['total' => money(1750), 'rest' => null]);
    foreach ([50, 150] as $amount) {
        Transactions::expense($this->workspace, $this->account, $amount, ['lines' => [['category_id' => categoryOf($this->workspace, "D{$amount}")->id]]]);
    }
    $top = ($this->widget)('top_categories', 'TopCategoriesWidget');
    expect(array_map(fn (array $entry) => [$entry['category']['name'] ?? '-', $entry['amount']['amount'], $entry['share']], $top['categories']))->toBe([['C0', 500, 2564], ['C1', 400, 2051], ['-', 350, 1795], ['C2', 300, 1538], ['C3', 200, 1026]])
        ->and($top['rest'])->toBe(['count' => 2, 'amount' => money(200), 'share' => 1026])->and($top['total'])->toBe(money(1950));
});
