<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Kernel\Money\Money;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/Helpers.php';

/**
 * Whatever two members do over the API with invoices, milestones, time and payments, in any order, wrong or right: statuses,
 * dues, the numbers of a project and balances agree with a simple count of the rows. The seed is in the name of the test, so
 * a failure can be run again.
 */
it('keeps invoices, dues, milestones and projects in step', function (int $seed) {
    $random = new Randomizer(new Mt19937($seed));
    $pick = fn (array $from) => $from === [] ? '01jabcdefghjkmnpqrstvwxyz0' : $from[$random->getInt(0, count($from) - 1)];
    Carbon::setTestNow('2026-03-15 10:00:00');
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($workspace, 'projects', 'invoicing', 'time_tracking');
    $users = [$workspace->owner, Tenants::member($workspace, 'admin')];
    $contact = contactOf($workspace, 'Client');
    $projects = [projectOf($workspace, $contact, ['hourly_rate' => Money::of(3333, 'EGP')]), projectOf($workspace, $contact, ['name' => 'App'])];
    $accounts = [Accounts::make($workspace, ['name' => 'A'], 100000), Accounts::make($workspace, ['name' => 'B', 'visibility' => 'private'], as: $users[1])];
    $milestones = $times = [];
    foreach ($projects as $n => $project) {
        for ($i = 0; $i < 4; $i++) {
            $milestones[] = [$n, milestoneOf($workspace, $project, 1000 * ($i + 1))->id];
            $times[] = [$n, timeOf($workspace, $project, 17 * ($i + 1))->id];
        }
    }
    $done = [];

    for ($step = 0; $step < 80; $step++) {
        $client = Tenants::as($this, $user = $pick($users), $workspace);
        [$invoices, $payments, $transactions, $dues] = Tenants::within($workspace, fn () => [
            Invoice::query()->orderBy('id')->pluck('id')->all(), DuePayment::query()->orderBy('id')->get()->all(), Transaction::query()->visibleTo($user)->orderBy('id')->pluck('id')->all(),
            Milestone::query()->whereNotNull('due_id')->orderBy('id')->pluck('due_id')->all(),
        ]);
        [$n, $milestone] = $pick($milestones);
        $account = $pick($accounts)->id;
        $invoice = '/api/v1/invoices/'.$pick($invoices);
        $items = [];
        foreach (range(1, $random->getInt(1, 3)) as $ignored) {
            // Now and then of the other project, or what is on another invoice.
            $items[] = $pick([
                ['description' => 'm', 'milestone_id' => $pick(array_values(array_filter($milestones, fn ($of) => $of[0] === $n || $random->getInt(0, 9) === 0)))[1]],
                ['description' => 't', 'time_entry_ids' => [$pick(array_values(array_filter($times, fn ($of) => $of[0] === $n)))[1]], 'unit_amount' => money(777)],
                ['description' => 'x', 'quantity' => $pick(['1', '0.33', '2.5']), 'unit_amount' => money($random->getInt(0, 5000))],
            ]);
        }
        $body = ['items' => $items, 'project_id' => $projects[$n]->id, 'discount' => $random->getInt(0, 4) === 0 ? money($random->getInt(0, 900)) : null];
        $pay = ['account_id' => $account, 'status' => $pick(['posted', 'posted', 'posted', 'draft', 'pending']), ...($random->getInt(0, 1) === 0 ? [] : ['amount' => money($random->getInt(1, 3000))])];
        $url = "/api/v1/projects/{$projects[$n]->id}/milestones/{$milestone}";

        $action = $random->getInt(0, 17);
        $response = match ($action) {
            0, 1, 2 => $client->postJson('/api/v1/invoices', $body),
            3 => $client->patchJson($invoice, $body),
            4, 5, 6 => $client->postJson("{$invoice}/issue"),
            7, 8, 9 => $client->postJson("{$invoice}/pay", $pay),
            10, 11 => $client->postJson("{$invoice}/void"),
            12 => $client->deleteJson($invoice),
            13 => $client->postJson($url.$pick(['/due', '/due', '/undo'])),
            14 => $client->postJson("/api/v1/dues/{$pick($dues)}/settle", $pay),
            15, 16 => $client->postJson("/api/v1/transactions/{$pick($transactions)}/".$pick(['void', 'void', 'post']), ['reason' => 'x']),
            17 => $payments === [] ? $client->patchJson($url, ['amount' => money($random->getInt(1, 5000))]) : $client->deleteJson("/api/v1/dues/{$pick($payments)->due_id}/payments/{$pick($payments)->id}"),
        };
        expect($response->status())->toBeLessThan(500, "Step {$step} of seed {$seed}: ".$response->getContent());
        $response->assertContract();
        $done[$action] = ($done[$action] ?? 0) + (int) ($response->status() < 300);
        assertBillingAddsUp($workspace);
        Transactions::assertBalanced($workspace);
    }

    // The numbers of the API, counted again in PHP.
    $rows = Tenants::within($workspace, fn () => Invoice::query()->with(['due.payments.transaction', 'work'])->get());
    $own = Tenants::within($workspace, fn () => Milestone::query()->with('due.payments.transaction')->get());
    $posted = fn ($due): int => $due?->payments->filter(fn ($payment) => $payment->transaction->status === 'posted')->sum(fn ($payment) => $payment->amount->amount) ?? 0;
    foreach ($users as $reader) {
        $client = Tenants::as($this, $reader, $workspace);
        $list = $client->getJson('/api/v1/invoices?limit=100')->assertOk()->assertContract();
        $live = $rows->whereNotIn('status', ['draft', 'void']);
        expect($list->json('meta.totals.billed.amount'))->toBe($live->sum(fn ($invoice) => $invoice->total->amount))->and($list->json('meta.totals.paid.amount'))->toBe($live->sum(fn ($invoice) => $posted($invoice->due)));
        foreach ($rows as $invoice) {
            $one = $client->getJson("/api/v1/invoices/{$invoice->id}")->assertOk()->assertContract();
            expect($one->json('data.paid.amount'))->toBe($posted($invoice->due));
        }
        foreach ($projects as $project) {
            $mine = $live->where('project_id', $project->id);
            $dues = $own->where('project_id', $project->id)->filter(fn ($milestone) => $milestone->due !== null && $milestone->due->status !== 'cancelled');
            $client->getJson("/api/v1/projects/{$project->id}")->assertOk()->assertContract()
                ->assertJsonPath('data.amounts.billed.amount', $mine->sum(fn ($invoice) => $invoice->total->amount) + $dues->sum(fn ($milestone) => $milestone->amount->amount))
                ->assertJsonPath('data.amounts.paid.amount', $mine->sum(fn ($invoice) => $posted($invoice->due)) + $dues->sum(fn ($milestone) => $posted($milestone->due)));
        }
    }
    $free = Tenants::within($workspace, fn () => TimeEntry::query()->count()) - $rows->where('status', '<>', 'void')->sum(fn ($invoice) => $invoice->work->whereNotNull('time_entry_id')->count());
    expect(Tenants::as($this, $users[0], $workspace)->getJson('/api/v1/time-entries?limit=100&filter[invoiced]=false')->assertOk()->json('data'))->toHaveCount($free);

    // It billed something and was paid.
    expect(array_sum(array_intersect_key($done, array_flip([4, 5, 6]))))->toBeGreaterThan(1)->and(array_sum(array_intersect_key($done, array_flip([7, 8, 9, 14]))))->toBeGreaterThan(0);
})->with(range(1, 12));
