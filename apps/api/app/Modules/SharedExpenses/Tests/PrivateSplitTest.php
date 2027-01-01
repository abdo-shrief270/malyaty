<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;

require_once __DIR__.'/Helpers.php';

// Somebody splits a dinner they paid from an account only they see. What each of the others owes is everybody's, and nothing else.
beforeEach(function () {
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'people_ledger');
    Features::enable($this->workspace, 'shared_expenses');
    $this->payer = Tenants::member($this->workspace, 'admin');
    $this->payer->forceFill(['name' => 'Payer Nobody Knows'])->save();
    $this->safe = Accounts::make($this->workspace, ['name' => 'Hidden safe', 'visibility' => 'private'], 100000, $this->payer);
    $this->sara = contactOf($this->workspace, 'Sara');
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->body = [
        'title' => 'Dinner', 'group_label' => 'Secret trip', 'account_id' => $this->safe->id, 'amount' => money(70001), 'description' => 'At the pearl', 'category_id' => categoryOf($this->workspace, 'Romance')->id,
        'split_method' => 'exact', 'shares' => [['contact_id' => null, 'amount' => money(48877)], ['contact_id' => $this->sara->id, 'amount' => money(21124)]],
    ];
    $this->split = ($this->client)($this->payer)->postJson('/api/v1/shared-expenses', $this->body)->assertCreated()->json('data');
    $this->due = $this->split['shares'][1]['due']['id'];
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    assertDuesAddUp($this->workspace);
    assertSplitsAddUp($this->workspace);
});

it('shows the others the debt and nothing of the expense', function () {
    $paid = ($this->client)($this->payer)->postJson("/api/v1/dues/{$this->due}/settle", ['account_id' => $this->safe->id, 'amount' => money(100)])->assertCreated()->json('data.payments.0.transaction_id');
    $expense = $this->split['transaction']['id'];
    foreach (everybodyElse($this->workspace) as $user) {
        $bodies = [];
        foreach (['shared-expenses', 'shared-expenses?filter[transaction_id]='.$expense, 'loans', 'people-balances', 'dues', "dues/{$this->due}", 'contacts', "contacts/{$this->sara->id}", "contacts/{$this->sara->id}/balance", 'transactions', 'accounts', 'reports/trend', 'reports/cash-flow', 'reports/by-category', 'dashboard'] as $path) {
            $bodies[$path] = ($this->client)($user)->getJson("/api/v1/{$path}")->assertOk()->getContent();
        }
        $bodies['activity'] = ($this->client)()->getJson('/api/v1/activity?limit=100')->assertOk()->getContent();
        $bodies['log'] = json_encode(Tenants::within($this->workspace, fn () => ActivityLog::query()->visibleTo($user->id)->get()->toArray()));
        foreach ($bodies as $path => $body) {
            // Not the ids, the account, the words, the total or the own part.
            foreach ([$paid, $this->safe->id, 'Hidden safe', 'At the pearl', 'Secret trip', '70001', '48877', ...(str_contains($path, 'filter') ? [] : [$expense])] as $secret) {
                expect($body)->not->toContain($secret);
            }
        }
        expect(json_decode($bodies['shared-expenses'], true)['data'])->toBe([])->and(json_decode($bodies['transactions'], true)['data'])->toBe([])
            ->and(json_decode($bodies['people-balances'], true)['data'][0]['receivable']['remaining_in_base'])->toBe(money(21024));

        // The due names where it comes from, and that leads nowhere.
        $origin = json_decode($bodies["dues/{$this->due}"], true)['data']['origin'];
        expect($origin)->toBe(['type' => 'shared_expense', 'id' => $this->split['id']]);
        $nobody = '01jabcdefghjkmnpqrstvwxyz0';
        foreach (['getJson' => [], 'patchJson' => ['title' => 'x'], 'deleteJson' => []] as $method => $data) {
            $ask = fn (string $id) => ($this->client)($user)->{$method}("/api/v1/shared-expenses/{$id}", $data)->assertNotFound()->getContent();
            expect($ask($origin['id']))->toBe($ask($nobody));
        }
        $split = fn (string $id) => ($this->client)($user)->postJson('/api/v1/shared-expenses', ['title' => 'x', 'transaction_id' => $id, 'split_method' => 'equal', 'shares' => [['contact_id' => $this->sara->id]]])->assertValidationFailed(['transaction_id'])->getContent();
        expect($split($expense))->toBe($split($nobody));
    }
});

it('does not say in the log who splits, changes and removes', function () {
    $url = "/api/v1/shared-expenses/{$this->split['id']}";
    ($this->client)($this->payer)->patchJson($url, ['title' => 'Supper'])->assertOk();
    ($this->client)($this->payer)->patchJson($url, ['split_method' => 'equal', 'shares' => [['contact_id' => $this->sara->id], ['contact_id' => contactOf($this->workspace, 'Mona')->id]]])->assertOk();
    ($this->client)($this->payer)->deleteJson("{$url}?cancel_transaction=true")->assertNoContent();

    $rows = Tenants::within($this->workspace, fn () => ActivityLog::query()->whereIn('subject_type', ['due', 'shared_expense'])->orderBy('id')->get());
    $ofDues = $rows->where('subject_type', 'due');
    expect($ofDues)->toHaveCount(6)->and($ofDues->flatMap(fn (ActivityLog $row) => [$row->user_id, $row->ip, $row->user_agent, $row->private_to])->filter()->all())->toBe([])
        ->and($rows->where('subject_type', 'shared_expense')->map(fn (ActivityLog $row) => [$row->action, $row->user_id, $row->private_to])->values()->all())
        ->toBe(array_map(fn (string $action) => ["shared_expense.{$action}", $this->payer->id, $this->payer->id], ['created', 'updated', 'updated', 'deleted']));
    $log = ($this->client)()->getJson('/api/v1/activity?limit=100')->assertOk()->getContent();
    expect($log)->not->toContain('shared_expense.')->not->toContain($this->split['transaction']['id']);
});

it('names nobody anywhere in the log for the first split and what is paid of it, or a refused loan', function () {
    $expectNobodyNamed = function (): void {
        $log = ($this->client)()->getJson('/api/v1/activity?limit=100')->assertOk()->assertJsonPath('meta.next_cursor', null)->getContent();
        expect($log)->toContain('category.created')->not->toContain($this->payer->id)->not->toContain('Payer Nobody Knows');
    };
    $expectNobodyNamed();
    ($this->client)($this->payer)->postJson("/api/v1/dues/{$this->due}/settle", ['account_id' => $this->safe->id, 'amount' => money(100)])->assertCreated();
    $expectNobodyNamed();
    // Its category is there before anything is locked, and stays when the loan is refused.
    ($this->client)($this->payer)->postJson('/api/v1/loans', ['direction' => 'lent', 'contact_id' => contactOf($this->workspace, 'Gone', ['is_archived' => true])->id, 'amount' => money(100), 'account_id' => $this->safe->id])
        ->assertValidationFailed(['contact_id']);
    $expectNobodyNamed();
});

it('follows the account when it is shared or hidden later', function () {
    $url = "/api/v1/shared-expenses/{$this->split['id']}";
    $turn = fn (string $visibility) => ($this->client)($this->payer)->patchJson("/api/v1/accounts/{$this->safe->id}", ['visibility' => $visibility])->assertOk();
    $turn('workspace');
    ($this->client)()->getJson($url)->assertOk()->assertJsonPath('data.own_part', money(48877))->assertJsonPath('data.can.update', true);
    ($this->client)()->patchJson($url, ['title' => 'Supper'])->assertOk();
    $theirs = ($this->client)()->postJson('/api/v1/shared-expenses', $this->body)->assertCreated()->json('data.id');
    $turn('private');
    ($this->client)()->getJson($url)->assertNotFound();
    ($this->client)()->getJson("/api/v1/shared-expenses/{$theirs}")->assertNotFound();
    expect(($this->client)()->getJson('/api/v1/shared-expenses')->json('data'))->toBe([]);
    // Now it is the owner's of the account, whoever split it.
    ($this->client)($this->payer)->patchJson("/api/v1/shared-expenses/{$theirs}", ['title' => 'Mine'])->assertOk();
});
