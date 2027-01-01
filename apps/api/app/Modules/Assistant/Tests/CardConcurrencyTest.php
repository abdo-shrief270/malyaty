<?php

use App\Modules\Contacts\Actions\DeleteContact;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Invoicing\Actions\SaveInvoice;
use App\Modules\Kernel\Money\Money;
use App\Modules\Projects\Actions\SaveMilestone;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\MilestoneBilling;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

require_once __DIR__.'/WorkHelpers.php';

// The card is approved in another process with a connection of its own, which sees only what is committed.
beforeEach(function () {
    DB::rollBack();
    working($this);
});

afterEach(function () {
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->owner->id)->delete();
});

/*
 * Somebody holds the row and has written nothing yet when the card is approved, and writes once the card waits for them. Whatever
 * they write shares the row of the workspace, so the card may not have that already.
 */
it('waits for who works on the same project or client, and they do not wait for it', function (array $card, Closure $hold, Closure $write, string $answer) {
    $project = projectFor($this);
    $ids = ['PROJECT' => $project['id'], 'CLIENT' => $this->client['id'], 'OTHER' => made($this, 'contacts', ['name' => 'Gamma', 'is_client' => true])['id']];
    $action = proposed($this, 'save_project', array_map(fn (string $value) => $ids[$value] ?? $value, $card));

    DB::beginTransaction();
    $process = Tenants::within($this->workspace, function () use ($hold, $write, $ids, $action) {
        $held = $hold($ids);
        $process = Process::timeout(60)->env(['CONCURRENT_CONFIRM' => json_encode([config('database.connections.pgsql'), $this->workspace->id, $this->owner->id, $action['id']])])
            ->start([PHP_BINARY, __DIR__.'/ConcurrentConfirm.php']);
        $isWaiting = fn (): bool => DB::scalar('select exists (select 1 from pg_locks where not granted and pg_backend_pid() = any (pg_blocking_pids(pid)))');
        while (! $isWaiting() && $process->running()) {
            $process->ensureNotTimedOut();
            usleep(20_000);
        }
        expect($process->running())->toBeTrue($process->output().$process->errorOutput());
        $write($held);

        return $process;
    }, as: $this->owner);
    DB::commit();

    $result = $process->wait();
    expect($result->errorOutput())->toBe('')->and($result->output())->toBe($answer);
})->with([
    'a stage that is added' => [
        ['project_id' => 'PROJECT', 'billing_type' => 'hourly', 'hourly_rate' => '500'],
        fn (array $ids) => app(MilestoneBilling::class)->project($ids['PROJECT']),
        fn (Project $project) => app(SaveMilestone::class)->handle($project, null, ['title' => 'Design', 'amount' => Money::of(100, 'EGP')]),
        'done',
    ],
    'an invoice that is written' => [
        ['project_id' => 'PROJECT', 'billing_type' => 'hourly', 'hourly_rate' => '500'],
        fn (array $ids) => app(MilestoneBilling::class)->project($ids['PROJECT']),
        fn (Project $project) => app(SaveInvoice::class)->handle(null, ['project_id' => $project->id, 'items' => [['description' => 'x', 'unit_amount' => Money::of(100, 'EGP')]]]),
        'done',
    ],
    'the client of a new project, who is deleted' => [
        ['contact_id' => 'OTHER', 'name' => 'Advice', 'billing_type' => 'hourly', 'hourly_rate' => '500'],
        fn (array $ids) => Contact::query()->lockForUpdate()->findOrFail($ids['OTHER']),
        fn (Contact $contact) => app(DeleteContact::class)->handle($contact),
        'assistant_action_failed',
    ],
    'another client, who is deleted' => [
        ['project_id' => 'PROJECT', 'contact_id' => 'OTHER', 'billing_type' => 'hourly', 'hourly_rate' => '500'],
        fn (array $ids) => Contact::query()->lockForUpdate()->findOrFail($ids['OTHER']),
        fn (Contact $contact) => app(DeleteContact::class)->handle($contact),
        'assistant_action_failed',
    ],
]);
