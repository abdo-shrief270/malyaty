<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-20 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($this->workspace, 'projects', 'invoicing', 'time_tracking');
    $this->contact = contactOf($this->workspace, 'Nile Coffee');
    $this->project = projectOf($this->workspace, $this->contact, ['hourly_rate' => Money::of(40000, 'EGP')]);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->write = fn (array $item, ?string $invoice = null) => ($this->client)()->json($invoice === null ? 'POST' : 'PATCH', '/api/v1/invoices'.($invoice === null ? '' : "/{$invoice}"), ['project_id' => $this->project->id, 'items' => [['description' => 'Work', ...$item]]]);
    $this->milestones = fn () => ($this->client)()->getJson("/api/v1/projects/{$this->project->id}")->assertOk()->assertContract()->json('data.milestones');
});

afterEach(fn () => assertBillingAddsUp($this->workspace));

it('takes a milestone over from its own due and gives it back', function (bool $isDue) {
    $milestone = milestoneOf($this->workspace, $this->project, 10000, isDue: $isDue);
    $invoice = ($this->write)(['milestone_id' => strtoupper($milestone->id)])->assertCreated()->assertContract()->assertJsonPath('data.total', money(10000))->assertJsonPath('data.items.0.milestone_id', $milestone->id);
    $url = '/api/v1/invoices/'.$invoice->json('data.id');
    $before = $isDue ? ['due', 'open'] : ['planned', null];

    // On a draft it is what it was, and on no other.
    expect(milestoneState($this->workspace, $milestone))->toBe($before)->and(($this->milestones)()[0]['invoice'])->toBe(['id' => $invoice->json('data.id'), 'number' => null, 'status' => 'draft', 'due_on' => null]);
    ($this->write)(['milestone_id' => $milestone->id])->assertApiError(409, 'work_already_invoiced')->assertContract();
    ($this->write)(['milestone_id' => $milestone->id, 'unit_amount' => money(9000)], $invoice->json('data.id'))->assertOk()->assertContract()->assertJsonPath('data.total', money(9000));
    ($this->client)()->deleteJson("/api/v1/projects/{$this->project->id}/milestones/{$milestone->id}")->assertStatus(409)->assertContract();
    ($this->client)()->deleteJson("/api/v1/projects/{$this->project->id}")->assertStatus(409)->assertContract();

    ($this->client)()->postJson("{$url}/issue")->assertOk();
    expect(milestoneState($this->workspace, $milestone))->toBe(['invoiced', $isDue ? 'cancelled' : null]);
    ($this->client)()->getJson("/api/v1/projects/{$this->project->id}")->assertJsonPath('data.amounts.billed', money(9000))->assertJsonPath('data.amounts.planned', money(0));

    // Paid through the invoice, and back when the money is.
    $account = Accounts::make($this->workspace);
    ($this->client)()->postJson("{$url}/pay", ['account_id' => $account->id, 'amount' => money(8999)])->assertCreated();
    expect(($this->milestones)()[0]['status'])->toBe('invoiced');
    $paid = ($this->client)()->postJson("{$url}/pay", ['account_id' => $account->id])->assertCreated()->json('data.payments.*.transaction_id');
    expect(($this->milestones)()[0]['status'])->toBe('paid');
    foreach ($paid as $id) {
        ($this->client)()->postJson("/api/v1/transactions/{$id}/void", ['reason' => 'x'])->assertOk();
    }
    expect(($this->milestones)()[0]['status'])->toBe('invoiced');

    ($this->client)()->postJson("{$url}/void")->assertOk()->assertContract()->assertJsonPath('data.items.0.milestone_id', $milestone->id);
    expect(milestoneState($this->workspace, $milestone))->toBe($before)->and(($this->milestones)()[0]['invoice'])->toBeNull();
    // Free for another one.
    ($this->write)(['milestone_id' => $milestone->id])->assertCreated();
})->with(['planned' => false, 'owed by itself' => true]);

it('does not ask twice for a milestone that is paid by itself', function () {
    $milestone = milestoneOf($this->workspace, $this->project, 10000, isDue: true);
    $draft = ($this->write)(['milestone_id' => $milestone->id])->assertCreated()->json('data.id');
    ($this->client)()->postJson("/api/v1/dues/{$milestone->due_id}/settle", ['account_id' => Accounts::make($this->workspace)->id, 'amount' => money(1), 'status' => 'draft'])->assertCreated();
    ($this->client)()->postJson("/api/v1/invoices/{$draft}/issue")->assertApiError(409, 'milestone_has_payments')->assertContract();
    ($this->client)()->deleteJson("/api/v1/invoices/{$draft}")->assertNoContent();
    ($this->write)(['milestone_id' => $milestone->id])->assertApiError(409, 'milestone_has_payments')->assertContract();
});

it('turns time into an item', function () {
    [$a, $b, $c] = [timeOf($this->workspace, $this->project, 50), timeOf($this->workspace, $this->project, 50), timeOf($this->workspace, $this->project, 20)];
    // 100 minutes are 1.67 hours, and 1.67 times 400 pounds is 668.
    $invoice = ($this->write)(['time_entry_ids' => [$a->id, strtoupper($b->id)], 'quantity' => '9'])->assertCreated()->assertContract()
        ->assertJsonPath('data.items.0.quantity', '1.67')->assertJsonPath('data.items.0.unit_amount', money(40000))->assertJsonPath('data.total', money(66800))->assertJsonPath('data.items.0.time_entry_ids', [$a->id, $b->id]);
    $id = $invoice->json('data.id');
    ($this->client)()->getJson("/api/v1/time-entries/{$a->id}")->assertContract()->assertJsonPath('data.is_invoiced', true)->assertJsonPath('data.invoice.id', $id)->assertJsonPath('data.can', ['update' => false, 'delete' => false]);
    ($this->client)()->patchJson("/api/v1/time-entries/{$a->id}", ['minutes' => 1])->assertApiError(409, 'time_entry_invoiced')->assertContract();
    ($this->client)()->deleteJson("/api/v1/time-entries/{$a->id}")->assertApiError(409, 'time_entry_invoiced')->assertContract();
    ($this->write)(['time_entry_ids' => [$b->id, $c->id]])->assertApiError(409, 'work_already_invoiced');
    $list = fn (string $flag) => ($this->client)()->getJson("/api/v1/time-entries?filter[invoiced]={$flag}")->assertOk()->assertContract();
    expect($list('true')->json('data.*.id'))->toEqualCanonicalizing([$a->id, $b->id])->and($list('false')->json('data.*.id'))->toBe([$c->id])->and($list('true')->json('meta.totals.not_invoiced_minutes'))->toBe(0);

    ($this->write)(['time_entry_ids' => [$c->id, $a->id], 'unit_amount' => money(100)], $id)->assertOk()->assertJsonPath('data.items.0.quantity', '1.17')->assertJsonPath('data.total', money(117));
    ($this->client)()->patchJson("/api/v1/time-entries/{$b->id}", ['minutes' => 60])->assertOk();
    ($this->client)()->postJson("/api/v1/invoices/{$id}/issue")->assertOk();
    ($this->client)()->postJson("/api/v1/invoices/{$id}/void")->assertOk()->assertJsonPath('data.items.0.time_entry_ids', [$c->id, $a->id]);
    expect($list('false')->json('data'))->toHaveCount(3);
    // The cancelled one still names it.
    ($this->client)()->deleteJson("/api/v1/time-entries/{$a->id}")->assertNoContent();
    ($this->client)()->getJson("/api/v1/invoices/{$id}")->assertOk()->assertContract()->assertJsonPath('data.items.0.time_entry_ids', [$c->id, $a->id]);
});

it('refuses work that does not fit', function () {
    $other = projectOf($this->workspace, $this->contact, ['name' => 'App']);
    $milestone = milestoneOf($this->workspace, $this->project);
    $time = timeOf($this->workspace, $this->project);
    $bad = [
        'items.0.milestone_id' => [['milestone_id' => milestoneOf($this->workspace, $other)->id], ['milestone_id' => '01j00000000000000000000000']],
        'items.0.time_entry_ids' => [
            ['time_entry_ids' => [timeOf($this->workspace, $other)->id]], ['time_entry_ids' => [$time->id, '01j00000000000000000000000']], ['time_entry_ids' => [$time->id, $time->id]],
            ['time_entry_ids' => [timeOf($this->workspace, $this->project, data: ['is_billable' => false])->id]], ['time_entry_ids' => [$time->id], 'milestone_id' => $milestone->id],
        ],
    ];
    foreach ($bad as $field => $items) {
        foreach ($items as $item) {
            ($this->write)($item)->assertValidationFailed([$field])->assertContract();
        }
    }
    ($this->client)()->postJson('/api/v1/invoices', ['project_id' => $this->project->id, 'items' => [['description' => 'a', 'milestone_id' => $milestone->id], ['description' => 'b', 'milestone_id' => $milestone->id]]])->assertValidationFailed(['items.1.milestone_id']);
    // Without a rate the time has no price.
    ($this->client)()->patchJson("/api/v1/projects/{$this->project->id}", ['hourly_rate' => null])->assertOk();
    ($this->write)(['time_entry_ids' => [$time->id]])->assertValidationFailed(['items.0.unit_amount']);
    // Without the module nobody knows the time.
    Features::disable($this->workspace, 'time_tracking');
    ($this->write)(['time_entry_ids' => [$time->id], 'unit_amount' => money(5)])->assertValidationFailed(['items.0.time_entry_ids']);
});

it('hides invoices in projects and time from who may not see them', function () {
    $milestone = milestoneOf($this->workspace, $this->project);
    $time = timeOf($this->workspace, $this->project);
    ($this->client)()->postJson('/api/v1/invoices', ['project_id' => $this->project->id, 'items' => [['description' => 'a', 'milestone_id' => $milestone->id], ['description' => 'b', 'time_entry_ids' => [$time->id]]]])->assertCreated();
    $reader = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Reader', ['projects.view', 'time_tracking.view']));
    ($this->client)($reader)->getJson("/api/v1/projects/{$this->project->id}")->assertOk()->assertContract()->assertJsonPath('data.milestones.0.invoice', null);
    ($this->client)($reader)->getJson("/api/v1/time-entries/{$time->id}")->assertOk()->assertContract()->assertJsonPath('data.is_invoiced', true)->assertJsonPath('data.invoice', null);
});

it('puts a milestone on an invoice only for who may change its project', function (bool $isDue) {
    $milestone = milestoneOf($this->workspace, $this->project, 500000, isDue: $isDue);
    $member = Tenants::member($this->workspace);
    $url = "/api/v1/projects/{$this->project->id}";
    $item = ['description' => 'x', 'milestone_id' => $milestone->id, 'unit_amount' => money(1)];
    ($this->client)($member)->postJson('/api/v1/invoices', ['project_id' => $this->project->id, 'items' => [$item]])->assertApiError(403, 'forbidden')->assertContract();
    $own = ($this->client)($member)->postJson('/api/v1/invoices', ['project_id' => $this->project->id, 'items' => [['description' => 'x', 'unit_amount' => money(1)]]])->assertCreated()->json('data.id');
    ($this->client)($member)->patchJson("/api/v1/invoices/{$own}", ['items' => [$item]])->assertApiError(403, 'forbidden')->assertContract();

    // Also when somebody else put it there.
    ($this->client)()->patchJson("/api/v1/invoices/{$own}", ['items' => [$item]])->assertOk()->assertJsonPath('data.can.issue', true);
    $seen = ($this->client)($member)->getJson("/api/v1/invoices/{$own}")->assertContract()->json('data.can');
    expect($seen)->toMatchArray(['update' => true, 'issue' => false, 'send' => false])->and(($this->client)($member)->getJson('/api/v1/invoices')->assertContract()->json('data.0.can'))->toBe($seen);
    foreach (['issue', 'send'] as $action) {
        ($this->client)($member)->postJson("/api/v1/invoices/{$own}/{$action}", $action === 'send' ? ['to' => 'a@b.example'] : [])->assertApiError(403, 'forbidden')->assertContract();
    }
    expect(milestoneState($this->workspace, $milestone))->toBe($isDue ? ['due', 'open'] : ['planned', null]);

    // Their own project is theirs to bill.
    $theirs = projectOf($this->workspace, $this->contact, ['name' => 'Theirs'], $member);
    $id = ($this->client)($member)->postJson('/api/v1/invoices', ['project_id' => $theirs->id, 'items' => [['description' => 'x', 'milestone_id' => milestoneOf($this->workspace, $theirs)->id]]])->assertCreated()->assertJsonPath('data.can.issue', true)->json('data.id');
    ($this->client)($member)->postJson("/api/v1/invoices/{$id}/issue")->assertOk();
    ($this->client)()->getJson($url)->assertJsonPath('data.milestones.0.status', $isDue ? 'due' : 'planned');
})->with(['planned' => false, 'owed by itself' => true]);

it('keeps the amount of a milestone while a draft has it', function () {
    $milestone = milestoneOf($this->workspace, $this->project, 10000, isDue: true);
    $draft = ($this->write)(['milestone_id' => $milestone->id])->assertCreated()->json('data.id');
    $change = fn (array $data) => ($this->client)()->patchJson("/api/v1/projects/{$this->project->id}/milestones/{$milestone->id}", $data);
    $change(['amount' => money(9000), 'title' => 'X'])->assertApiError(409, 'milestone_on_invoice')->assertContract();
    $change(['title' => 'New', 'due_on' => '2027-02-01', 'amount' => money(10000)])->assertOk()->assertContract()->assertJsonPath('data.title', 'New')->assertJsonPath('data.due_on', '2027-02-01');
    ($this->client)()->deleteJson("/api/v1/invoices/{$draft}")->assertNoContent();
    $change(['amount' => money(9000)])->assertOk()->assertJsonPath('data.amount', money(9000));
});

it('takes only so much time on one invoice', function () {
    $ids = array_fill(0, 501, '01j00000000000000000000000');
    $items = [['description' => 'a', 'time_entry_ids' => $ids], ['description' => 'b', 'time_entry_ids' => array_slice($ids, 0, 500)]];
    foreach ([$items, [['description' => 'a', 'time_entry_ids' => [...$ids, ...$ids]]], array_fill(0, 100, ['description' => 'a', 'time_entry_ids' => [...$ids, ...$ids]])] as $many) {
        ($this->client)()->postJson('/api/v1/invoices', ['project_id' => $this->project->id, 'items' => $many])->assertValidationFailed(['items'])->assertContract();
    }
    // One less is looked at.
    array_pop($items[0]['time_entry_ids']);
    ($this->client)()->postJson('/api/v1/invoices', ['project_id' => $this->project->id, 'items' => $items])->assertValidationFailed(['items.0.time_entry_ids']);
});

it('takes no work of another workspace', function () {
    $other = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($other, 'projects', 'invoicing', 'time_tracking');
    $theirs = projectOf($other);
    ($this->write)(['milestone_id' => milestoneOf($other, $theirs)->id])->assertValidationFailed(['items.0.milestone_id'])->assertContract();
    ($this->write)(['time_entry_ids' => [timeOf($this->workspace, $this->project)->id, timeOf($other, $theirs)->id]])->assertValidationFailed(['items.0.time_entry_ids'])->assertContract();
});
