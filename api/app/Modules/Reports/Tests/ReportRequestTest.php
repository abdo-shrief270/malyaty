<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

const REPORTS = ['by-category', 'trend', 'cash-flow'];

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->get = fn (string $report, array $query = [], $user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace)->getJson("/api/v1/reports/{$report}?".http_build_query($query));
});

it('is about this month unless somebody says otherwise, in the time of the workspace', function (string $report) {
    // Already April in Cairo.
    Carbon::setTestNow('2026-03-31 22:30:00');
    ($this->get)($report)->assertOk()->assertContract()->assertJsonPath('data.period', ['from' => '2026-04-01', 'to' => '2026-04-30']);
    Carbon::setTestNow('2026-03-31 21:30:00');
    ($this->get)($report, ['from' => '', 'to' => ''])->assertOk()->assertJsonPath('data.period', ['from' => '2026-03-01', 'to' => '2026-03-31']);
})->with(REPORTS);

it('refuses a period it cannot read', function (string $report, array $query, string $field) {
    ($this->get)($report, $query)->assertValidationFailed([$field])->assertContract();
})->with(REPORTS)->with([
    'the end before the start' => [['from' => '2026-03-02', 'to' => '2026-03-01'], 'to'],
    'no end' => [['from' => '2026-03-02'], 'to'],
    'no start' => [['to' => '2026-03-02'], 'from'],
    'a day that is none' => [['from' => '2026-02-30', 'to' => '2026-03-01'], 'from'],
    'a day that is none, long before the end' => [['from' => '2026-02-30', 'to' => '2026-06-30'], 'from'],
    'an end that is none' => [['from' => '2026-02-01', 'to' => '2026-06-31'], 'to'],
    'a day without its zeros' => [['from' => '2026-2-1', 'to' => '2026-06-30'], 'from'],
    'a time' => [['from' => '2026-03-01T00:00:00Z', 'to' => '2026-03-01'], 'from'],
    'a list' => [['from' => ['2026-03-01'], 'to' => '2026-03-01'], 'from'],
    'a day before all days' => [['from' => '0001-01-01', 'to' => '0001-01-02'], 'from'],
    'a day after all days' => [['from' => '2200-12-31', 'to' => '2201-01-01'], 'to'],
    'more than five years' => [['from' => '2021-03-15', 'to' => '2026-03-15'], 'to'],
    'more than five years from a leap day' => [['from' => '2024-02-29', 'to' => '2029-02-28'], 'to'],
]);

it('takes one day and five years', function (string $report) {
    foreach ([['2028-02-29', '2028-02-29'], ['2021-03-15', '2026-03-14'], ['1900-01-01', '1904-12-31']] as [$from, $to]) {
        ($this->get)($report, ['from' => $from, 'to' => $to, ...($report === 'by-category' ? [] : ['interval' => 'week'])])->assertOk()->assertContract()->assertJsonPath('data.period', ['from' => $from, 'to' => $to]);
    }
})->with(REPORTS);

it('refuses what it does not know', function (string $report, array $query, string $field) {
    ($this->get)($report, $query)->assertValidationFailed([$field])->assertContract();
})->with([
    ['by-category', ['type' => 'transfer'], 'type'], ['by-category', ['type' => ['income']], 'type'], ['trend', ['filter' => ['type' => 'x']], 'filter.type'],
    ['trend', ['interval' => 'day'], 'interval'], ['cash-flow', ['interval' => ['week']], 'interval'],
    ['trend', ['filter' => ['account_id' => 'x']], 'filter.account_id'], ['by-category', ['filter' => ['tag_id' => ['x']]], 'filter.tag_id'],
    ['cash-flow', ['filter' => ['account_id' => '1 or 1=1']], 'filter.account_id'], ['cash-flow', ['filter' => 'x'], 'filter'],
    // It would show numbers nobody asked for.
    ['cash-flow', ['filter' => ['tag_id' => '01jabcdefghjkmnpqrstvwxyz0']], 'filter.tag_id'], ['cash-flow', ['filter' => ['category_id' => '01jabcdefghjkmnpqrstvwxyz0']], 'filter.category_id'],
    ['cash-flow', ['filter' => ['contact_id' => '01jabcdefghjkmnpqrstvwxyz0']], 'filter.contact_id'], ['cash-flow', ['filter' => ['type' => 'income']], 'filter.type'],
    ['by-category', ['filter' => ['type' => 'income']], 'filter.type'],
]);

it('answers a filter nobody has as a list does', function (string $report) {
    $query = ['filter' => ['colour' => 'red']];
    Tenants::as($this, $this->workspace->owner, $this->workspace)->getJson('/api/v1/transactions?'.http_build_query($query))->assertOk();
    expect(($this->get)($report, $query)->assertOk()->assertContract()->json())->toBe(($this->get)($report)->json());
    ($this->get)($report, ['filter' => ['account_id' => '']])->assertOk();
})->with(REPORTS);

it('says the same of an id that is not there, of another workspace or of somebody else', function () {
    $other = Tenants::workspace();
    $member = Tenants::member($this->workspace);
    $ids = [
        'account_id' => [Accounts::make($other)->id, Accounts::make($this->workspace, ['visibility' => 'private'], as: $member)->id],
        'contact_id' => [contactOf($other)->id], 'tag_id' => [tagOf($other, 'x')->id], 'category_id' => [categoryOf($other)->id],
    ];
    foreach ($ids as $field => $hidden) {
        $nobody = '01jabcdefghjkmnpqrstvwxyz0';
        foreach ($field === 'account_id' ? REPORTS : ['by-category', 'trend'] as $report) {
            $answers = array_map(fn (string $id) => ($this->get)($report, ['filter' => [$field => $id]])->assertValidationFailed(["filter.{$field}"])->assertContract()->json(), [$nobody, ...$hidden]);
            expect(array_unique($answers, SORT_REGULAR))->toHaveCount(1)->and($answers[0]['error']['details']['fields'])->toHaveCount(1);
        }
    }
    ($this->get)('cash-flow', ['filter' => ['account_id' => $ids['account_id'][1]]], $member)->assertOk();
});

it('takes ids in capitals, and things in the archive', function () {
    $account = Accounts::make($this->workspace);
    Transactions::expense($this->workspace, $account, 700);
    Tenants::as($this, $this->workspace->owner, $this->workspace)->postJson("/api/v1/accounts/{$account->id}/archive")->assertOk();
    expect(($this->get)('trend', ['filter' => ['account_id' => strtoupper($account->id)]])->assertOk()->json('data.totals.expense.amount'))->toBe(700)
        ->and(($this->get)('cash-flow', ['filter' => ['account_id' => strtoupper($account->id)]])->assertOk()->json('data.totals.end_balance.amount'))->toBe(-700);
});

it('needs the permission, which every system role has', function (string $report) {
    foreach (Role::query()->where('is_system', true)->pluck('key')->all() as $role) {
        $user = $role === Role::OWNER ? $this->workspace->owner : Tenants::member($this->workspace, $role);
        ($this->get)($report, user: $user)->assertOk()->assertContract();
    }
    $clerk = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Clerk', ['transactions.view', 'accounts.view']));
    ($this->get)($report, user: $clerk)->assertApiError(403, 'forbidden')->assertContract();
    $reader = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Reader', ['reports.view']));
    ($this->get)($report, user: $reader)->assertOk();
})->with(REPORTS);

it('is for members only', function (string $report) {
    $this->getJson("/api/v1/reports/{$report}")->assertApiError(401, 'unauthenticated')->assertContract();
    ($this->get)($report, user: Tenants::workspace()->owner)->assertApiError(403, 'workspace_forbidden')->assertContract();
})->with(REPORTS);
