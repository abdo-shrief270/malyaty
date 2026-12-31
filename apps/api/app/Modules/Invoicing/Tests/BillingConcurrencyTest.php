<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/ConcurrentBilling.php';

// Real processes with real connections, each running the Actions, as SettleConcurrencyTest of Contacts does it.
beforeEach(function () {
    DB::rollBack();
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($this->workspace, 'projects', 'invoicing', 'time_tracking');
    $this->owner = $this->workspace->owner;
    $this->actingAs($this->owner);
    $this->member = Tenants::member($this->workspace, 'admin');
    [$this->a, $this->b] = [Accounts::make($this->workspace, ['name' => 'A'], 100000), Accounts::make($this->workspace, ['name' => 'B'], 100000)];
    $this->project = projectOf($this->workspace);
    $this->start = function (array $pieces, int $pause = 0): InvokedProcess {
        $process = Process::timeout(90)->env(['CONCURRENT_BILLING' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $this->member->id, $pause, $pieces])])
            ->start([PHP_BINARY, __DIR__.'/ConcurrentBilling.php']);
        $process->waitUntil(fn (string $type, string $output) => str_contains($output, 'started') || $type === 'err');

        return $process;
    };
    $this->answers = function (InvokedProcess $process): array {
        $result = $process->wait();
        expect($result->errorOutput())->toBe('');

        return json_decode(str_replace('started', '', $result->output()), true) ?? $this->fail($result->output());
    };
    $this->do = fn (array $work): string => Tenants::within($this->workspace, fn () => performBilling($work), as: $this->owner);
});

afterEach(function () {
    assertBillingAddsUp($this->workspace);
    Transactions::assertBalanced($this->workspace);
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->whereIn('id', [$this->owner->id, $this->member->id])->delete();
});

/*
 * P is the project, A and B are accounts, T is time, M a planned milestone and N one that is due (ND its due). D and E are drafts,
 * I and J issued invoices (ID the due of I), DM and DN are drafts with M and N on them, IM an issued one with N. The first runs in another process and stays
 * in its transaction, so the second waits and decides on what is left. Whatever it answers, all adds up afterwards.
 */
it('lets the second of two wait, and decides on what the first left', function (array $first, array $second, string $answer) {
    $used = array_filter([...$first, ...$second], is_string(...));
    $on = fn (array $item, bool $isIssued = false) => invoiceOf($this->workspace, ['project_id' => $this->project->id, 'items' => [['description' => 'x', ...$item]]], isIssued: $isIssued);
    $plain = fn (bool $isIssued = false) => invoiceOf($this->workspace, ['project_id' => $this->project->id], 100, $isIssued);
    $ids = ['P' => $this->project->id, 'A' => $this->a->id, 'B' => $this->b->id];
    $ids['T'] = timeOf($this->workspace, $this->project)->id;
    $ids['M'] = milestoneOf($this->workspace, $this->project, 100)->id;
    $due = milestoneOf($this->workspace, $this->project, 100, isDue: true);
    [$ids['N'], $ids['ND']] = [$due->id, $due->due_id];
    foreach (['D' => fn () => $plain(), 'E' => fn () => $plain(), 'I' => fn () => $plain(true), 'J' => fn () => $plain(true), 'DM' => fn () => $on(['milestone_id' => $ids['M']]), 'DN' => fn () => $on(['milestone_id' => $ids['N']]), 'IM' => fn () => $on(['milestone_id' => $ids['N']], true)] as $name => $make) {
        if (in_array($name, $used, true) || ($name === 'I' && in_array('ID', $used, true))) {
            $invoice = $make();
            [$ids[$name], $ids["{$name}D"]] = [$invoice->id, $invoice->due_id];
        }
    }
    $of = fn (array $work): array => array_map(fn (mixed $part) => $ids[$part] ?? $part, $work);
    $other = ($this->start)([$of($first)], 400);

    expect(($this->do)($of($second)))->toBe($answer)->and(($this->answers)($other))->toBe(['ok']);
    $numbers = Tenants::within($this->workspace, fn () => Invoice::query()->whereNotNull('issued_at')->orderBy('number')->pluck('number')->all());
    expect($numbers)->toBe(array_map(fn (int $n) => sprintf('INV-%04d', $n), array_keys(array_fill(1, count($numbers), null))));
})->with([
    'two issues' => [['issue', 'D'], ['issue', 'E'], 'ok'],
    'one issue twice' => [['issue', 'D'], ['issue', 'D'], 'invoice_not_draft'],
    'changing what is being issued' => [['issue', 'D'], ['reprice', 'D', 70], 'invoice_not_draft'],
    'issuing what is being changed' => [['reprice', 'D', 70], ['issue', 'D'], 'ok'],
    'issuing what is being emptied' => [['reprice', 'D', 0], ['issue', 'D'], 'invoice_total_zero'],
    'deleting what is being issued' => [['issue', 'D'], ['delete_invoice', 'D'], 'invoice_not_draft'],
    'issuing what is being deleted' => [['delete_invoice', 'D'], ['issue', 'D'], 'not_found'],
    'typing a number that is being taken' => [['issue', 'D'], ['number', 'E', 'INV-0001'], 'validation_failed'],
    'one typed number twice' => [['number', 'D', 'X'], ['number', 'E', 'X'], 'validation_failed'],
    'issuing while the counter moves' => [['counter', 1], ['issue', 'D'], 'ok'],
    'paying twice' => [['pay', 'I', 'A'], ['pay', 'I', 'B'], 'due_over_settled'],
    'paying at the due and at the invoice' => [['settle', 'ID', 'A', 60], ['pay', 'I', 'B'], 'due_over_settled'],
    'cancelling what is paid at its due' => [['settle', 'ID', 'A', 1], ['cancel_invoice', 'I'], 'due_has_payments'],
    'paying what is being cancelled' => [['cancel_invoice', 'I'], ['pay', 'I', 'A'], 'due_cancelled'],
    'paying at the due what is being cancelled' => [['cancel_invoice', 'I'], ['settle', 'ID', 'A'], 'due_cancelled'],
    'cancelling twice' => [['cancel_invoice', 'I'], ['cancel_invoice', 'I'], 'invoice_is_void'],
    'two that are cancelled' => [['cancel_invoice', 'I'], ['cancel_invoice', 'J'], 'ok'],
    'time on two drafts' => [['invoice_time', 'T', 'P'], ['invoice_time', 'T', 'P'], 'work_already_invoiced'],
    'changing time that is being billed' => [['invoice_time', 'T', 'P'], ['change_time', 'T', 5], 'time_entry_invoiced'],
    'billing time that is being changed' => [['change_time', 'T', 5], ['invoice_time', 'T', 'P'], 'ok'],
    'deleting time that is being billed' => [['invoice_time', 'T', 'P'], ['delete_time', 'T'], 'time_entry_invoiced'],
    'billing time that is being deleted' => [['delete_time', 'T'], ['invoice_time', 'T', 'P'], 'validation_failed'],
    'a milestone on two drafts' => [['invoice_milestone', 'M', 'P'], ['invoice_milestone', 'M', 'P'], 'work_already_invoiced'],
    'a milestone due twice' => [['owe_milestone', 'M'], ['owe_milestone', 'M'], 'milestone_not_planned'],
    'taking a milestone back twice' => [['undo_milestone', 'N'], ['undo_milestone', 'N'], 'milestone_not_due'],
    'paying a milestone that is being taken back' => [['undo_milestone', 'N'], ['settle', 'ND', 'A'], 'due_cancelled'],
    'taking back a milestone that is being paid' => [['settle', 'ND', 'A', 1], ['undo_milestone', 'N'], 'due_has_payments'],
    'changing the price of what is being paid' => [['settle', 'ND', 'A', 60], ['reprice_milestone', 'N', 50], 'validation_failed'],
    'billing a milestone that is being paid' => [['settle', 'ND', 'A', 1], ['invoice_milestone', 'N', 'P'], 'milestone_has_payments'],
    'marking due what is being issued' => [['issue', 'DM'], ['owe_milestone', 'M'], 'milestone_not_planned'],
    'issuing what is being marked due' => [['owe_milestone', 'M'], ['issue', 'DM'], 'ok'],
    'deleting a milestone that is being billed' => [['invoice_milestone', 'M', 'P'], ['delete_milestone', 'M'], 'milestone_is_fixed'],
    'billing a milestone that is being deleted' => [['delete_milestone', 'M'], ['invoice_milestone', 'M', 'P'], 'validation_failed'],
    'paying at the old due what an invoice takes over' => [['issue', 'DN'], ['settle', 'ND', 'A'], 'due_cancelled'],
    'issuing what is being paid at its own due' => [['settle', 'ND', 'A', 1], ['issue', 'DN'], 'milestone_has_payments'],
    'marking due what an invoice gives back' => [['cancel_invoice', 'IM'], ['owe_milestone', 'N'], 'milestone_not_planned'],
    'taking back what an invoice gives back' => [['cancel_invoice', 'IM'], ['undo_milestone', 'N'], 'ok'],
    'another amount for what is being put on a draft' => [['invoice_milestone', 'N', 'P'], ['reprice_milestone', 'N', 50], 'milestone_on_invoice'],
    'another currency for what is being billed' => [['invoice_time', 'T', 'P'], ['other_currency', 'P'], 'project_is_billed'],
]);

it('skips a number that is being typed', function () {
    [$typed, $issued] = [invoiceOf($this->workspace, ['project_id' => $this->project->id]), invoiceOf($this->workspace, ['project_id' => $this->project->id])];
    $other = ($this->start)([['number', $typed->id, 'INV-0001']], 400);
    expect(($this->do)(['issue', $issued->id]))->toBe('ok')->and(($this->answers)($other))->toBe(['ok']);
    expect(Tenants::within($this->workspace, fn () => $issued->refresh()->number))->toBe('INV-0002');
});

it('issues a number that a draft gives up at the same time', function (array $first, array $second) {
    [$typed, $before, $issued] = array_map(fn () => invoiceOf($this->workspace, ['project_id' => $this->project->id]), range(1, 3));
    ($this->do)(['number', $typed->id, 'INV-0001']);
    ($this->do)(['issue', $before->id]);
    $of = fn (array $work): array => array_map(fn (mixed $part) => ['T' => $typed->id, 'D' => $issued->id][$part] ?? $part, $work);
    $other = ($this->start)([$of($first)], 400);
    expect(($this->do)($of($second)))->toBe('ok')->and(($this->answers)($other))->toBe(['ok']);
    // Either this one got it, or the next one does.
    ($this->do)(['issue', invoiceOf($this->workspace, ['project_id' => $this->project->id])->id]);
    expect(Tenants::within($this->workspace, fn () => Invoice::query()->whereNotNull('issued_at')->orderBy('number')->pluck('number')->all()))->toBe(['INV-0001', 'INV-0002', 'INV-0003']);
})->with([
    'issuing while it is deleted' => [['delete_invoice', 'T'], ['issue', 'D']], 'deleting it while another is issued' => [['issue', 'D'], ['delete_invoice', 'T']],
    'issuing while it is changed' => [['number', 'T', 'X'], ['issue', 'D']], 'taking it off while another is issued' => [['issue', 'D'], ['number', 'T', null]],
]);

it('gets into no deadlock', function (int $seed) {
    $random = new Randomizer(new Mt19937($seed));
    $times = array_map(fn () => timeOf($this->workspace, $this->project)->id, range(1, 2));
    $milestones = array_map(fn () => milestoneOf($this->workspace, $this->project, 100, isDue: $random->getInt(0, 1) === 1), range(1, 3));
    $invoices = [
        invoiceOf($this->workspace, ['project_id' => $this->project->id], 100, true), invoiceOf($this->workspace, ['project_id' => $this->project->id], 100),
        invoiceOf($this->workspace, ['project_id' => $this->project->id, 'items' => [['description' => 'x', 'milestone_id' => $milestones[0]->id]]], isIssued: true),
    ];
    $dues = array_values(array_filter([$invoices[0]->due_id, $invoices[2]->due_id, $milestones[1]->due_id, $milestones[2]->due_id]));
    $pick = fn (array $from) => $from[$random->getInt(0, count($from) - 1)];
    $work = fn (): array => match ($random->getInt(0, 12)) {
        0, 1 => ['issue', $pick($invoices)->id],
        2 => ['cancel_invoice', $pick($invoices)->id],
        3, 4 => ['pay', $pick($invoices)->id, $pick([$this->a, $this->b])->id],
        5, 6 => ['settle', $pick($dues), $pick([$this->a, $this->b])->id, 10],
        7 => ['invoice_time', $pick($times), $this->project->id],
        8 => ['invoice_milestone', $pick($milestones)->id, $this->project->id],
        9 => ['owe_milestone', $pick($milestones)->id],
        10 => ['undo_milestone', $pick($milestones)->id],
        11 => ['take_off', $pick($dues)],
        12 => ['change_time', $pick($times), $random->getInt(1, 60)],
    };
    $others = array_map(fn () => ($this->start)(array_map(fn () => $work(), range(1, 15))), range(1, 3));
    foreach (range(1, 15) as $ignored) {
        ($this->do)($work());
    }
    foreach ($others as $other) {
        expect(($this->answers)($other))->toHaveCount(15);
    }
})->with(range(1, 6));
