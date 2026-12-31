<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Models\Due;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-20 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($this->workspace, 'projects');
    $this->contact = contactOf($this->workspace, 'Nile Coffee');
    $this->project = projectOf($this->workspace, $this->contact);
    $this->account = Accounts::make($this->workspace);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->url = "/api/v1/projects/{$this->project->id}/milestones";
    $this->due = fn (string $id): Due => Tenants::within($this->workspace, fn () => Due::query()->findOrFail($id));
});

afterEach(function () {
    Transactions::assertBalanced($this->workspace);
    assertDuesAddUp($this->workspace);
});

it('goes from planned to paid and back', function () {
    $planned = ($this->client)()->postJson($this->url, ['title' => 'Design', 'amount' => money(10000), 'due_on' => '2026-12-10'])->assertCreated()->assertContract()->json('data');
    expect($planned)->toBe([
        'id' => $planned['id'], 'title' => 'Design', 'amount' => money(10000), 'due_on' => '2026-12-10', 'status' => 'planned', 'is_overdue' => false, 'paid' => money(0), 'due_id' => null, 'invoice' => null,
        'can' => ['update' => true, 'delete' => true, 'mark_due' => true, 'undo' => false], 'created_at' => '2026-12-20T10:00:00Z',
    ]);
    $url = "{$this->url}/{$planned['id']}";

    $owed = ($this->client)()->postJson("{$url}/due")->assertOk()->assertContract()->assertJsonPath('data.status', 'due')->assertJsonPath('data.is_overdue', true)
        ->assertJsonPath('data.can', ['update' => true, 'delete' => false, 'mark_due' => false, 'undo' => true])->json('data');
    ($this->client)()->getJson("/api/v1/dues/{$owed['due_id']}")->assertOk()->assertJsonPath('data.kind', 'milestone')->assertJsonPath('data.title', 'Design')->assertJsonPath('data.amount', money(10000))
        ->assertJsonPath('data.due_on', '2026-12-10')->assertJsonPath('data.project_id', $this->project->id)->assertJsonPath('data.contact.id', $this->contact->id)->assertJsonPath('data.origin', ['type' => 'project_milestone', 'id' => $planned['id']]);
    ($this->client)()->postJson("{$url}/due")->assertApiError(409, 'milestone_not_planned')->assertContract();
    ($this->client)()->deleteJson($url)->assertApiError(409, 'milestone_is_fixed')->assertContract();

    $part = ($this->client)()->postJson("/api/v1/dues/{$owed['due_id']}/settle", ['account_id' => $this->account->id, 'amount' => money(4000)])->assertCreated()->json('data.payments.0.transaction_id');
    ($this->client)()->getJson("/api/v1/projects/{$this->project->id}")->assertOk()->assertContract()->assertJsonPath('data.milestones.0.status', 'due')->assertJsonPath('data.milestones.0.paid', money(4000))->assertJsonPath('data.milestones.0.can.undo', false);
    ($this->client)()->postJson("{$url}/undo")->assertApiError(409, 'due_has_payments')->assertContract();

    $rest = ($this->client)()->postJson("/api/v1/dues/{$owed['due_id']}/settle", ['account_id' => $this->account->id])->assertCreated()->json('data.payments.1.transaction_id');
    ($this->client)()->getJson("/api/v1/projects/{$this->project->id}")->assertJsonPath('data.milestones.0.status', 'paid')->assertJsonPath('data.milestones.0.can.update', false)->assertJsonPath('data.milestone_counts', ['total' => 1, 'paid' => 1]);
    ($this->client)()->patchJson($url, ['title' => 'X'])->assertApiError(409, 'milestone_is_fixed')->assertContract();

    foreach ([$rest, $part] as $transaction) {
        ($this->client)()->postJson("/api/v1/transactions/{$transaction}/void", ['reason' => 'x'])->assertOk();
        expect(milestoneState($this->workspace, $planned['id'])[0])->toBe('due');
    }
    ($this->client)()->postJson("{$url}/undo")->assertOk()->assertContract()->assertJsonPath('data.status', 'planned')->assertJsonPath('data.due_id', null);
    ($this->client)()->postJson("{$url}/undo")->assertApiError(409, 'milestone_not_due')->assertContract();
    expect(($this->due)($owed['due_id'])->status)->toBe('cancelled');
    // Marked again it is owed anew.
    expect(($this->client)()->postJson("{$url}/due")->assertOk()->json('data.due_id'))->not->toBe($owed['due_id']);
});

it('changes what is owed along with the milestone', function () {
    $milestone = milestoneOf($this->workspace, $this->project, 10000, isDue: true);
    $url = "{$this->url}/{$milestone->id}";
    ($this->client)()->patchJson($url, ['title' => 'Drafts', 'amount' => money(8000), 'due_on' => '2027-01-05'])->assertOk()->assertContract()->assertJsonPath('data.amount', money(8000));
    $due = ($this->due)($milestone->due_id);
    expect([$due->title, $due->amount->amount, $due->due_on])->toBe(['Drafts', 8000, '2027-01-05']);

    ($this->client)()->postJson("/api/v1/dues/{$due->id}/settle", ['account_id' => $this->account->id, 'amount' => money(3000)])->assertCreated();
    // Waiting money counts too.
    ($this->client)()->postJson("/api/v1/dues/{$due->id}/settle", ['account_id' => $this->account->id, 'amount' => money(1000), 'status' => 'draft'])->assertCreated();
    ($this->client)()->patchJson($url, ['amount' => money(3999)])->assertValidationFailed(['amount'])->assertContract();
    ($this->client)()->patchJson($url, ['amount' => money(4000)])->assertOk()->assertJsonPath('data.status', 'due');
    // Nothing else changes with a request that says nothing new.
    ($this->client)()->patchJson($url, [])->assertOk();
    expect(logOf($this->workspace, $milestone->id)->pluck('action')->countBy()->all())->toBe(['milestone.created' => 1, 'milestone.updated' => 3]);
});

it('is paid when it is lowered to what was paid of it', function () {
    $milestone = milestoneOf($this->workspace, $this->project, 10000, isDue: true);
    ($this->client)()->postJson("/api/v1/dues/{$milestone->due_id}/settle", ['account_id' => $this->account->id, 'amount' => money(3000)])->assertCreated();
    ($this->client)()->patchJson("{$this->url}/{$milestone->id}", ['amount' => money(3000)])->assertOk()->assertContract()->assertJsonPath('data.status', 'paid');
    expect(milestoneState($this->workspace, $milestone))->toBe(['paid', 'settled']);
});

it('refuses bad input', function (array $data, string $field) {
    ($this->client)()->postJson($this->url, ['title' => 'X', 'amount' => money(100), ...$data])->assertValidationFailed([$field])->assertContract();
    ($this->client)()->patchJson("{$this->url}/".milestoneOf($this->workspace, $this->project)->id, $data)->assertValidationFailed([$field])->assertContract();
})->with([
    'no title' => [['title' => ''], 'title'],
    'nothing to pay' => [['amount' => ['amount' => 0, 'currency' => 'EGP']], 'amount'],
    'too much' => [['amount' => ['amount' => 1000000000000000, 'currency' => 'EGP']], 'amount.amount'],
    'another currency' => [['amount' => ['amount' => 1, 'currency' => 'USD']], 'amount'],
    'no day' => [['due_on' => 'soon'], 'due_on'],
]);

it('says nobody who paid from a private account', function () {
    $milestone = milestoneOf($this->workspace, $this->project, 100, isDue: true);
    $member = Tenants::member($this->workspace, 'admin');
    $private = Accounts::make($this->workspace, ['visibility' => 'private'], as: $member);
    ($this->client)($member)->postJson("/api/v1/dues/{$milestone->due_id}/settle", ['account_id' => $private->id])->assertCreated();
    $entry = logOf($this->workspace, $milestone->id)->last();
    expect($entry->changes)->toEqual(['status' => ['old' => 'due', 'new' => 'paid']])->and($entry->user_id)->toBeNull();
});
