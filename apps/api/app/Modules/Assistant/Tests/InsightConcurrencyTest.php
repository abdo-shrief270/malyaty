<?php

use App\Modules\Assistant\Actions\AskInsight;
use App\Modules\Assistant\Jobs\WriteInsightJob;
use App\Modules\Assistant\Models\Insight;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Helpers.php';

// Two real connections. The second one sees only what is committed, so this leaves the transaction of the test and cleans up itself.
beforeEach(function () {
    DB::rollBack();
    chatting($this);
    Transactions::expense($this->workspace, $this->cash, 1000);
    config(['database.connections.second' => config('database.connections.pgsql')]);
});

afterEach(function () {
    DB::purge('second');
    DB::statement('set lock_timeout = 0');
    DB::table('workspaces')->where('id', $this->workspace->id)->delete();
    DB::table('users')->where('id', $this->workspace->owner_id)->delete();
});

it('makes one of two requests at once, also for a month nothing was asked about', function () {
    Queue::fake();
    $month = now($this->workspace->timezone)->format('Y-m');
    $ask = fn () => Tenants::within($this->workspace, fn () => app(AskInsight::class)->handle($this->owner, $month), as: $this->owner);

    DB::setDefaultConnection('second');
    DB::beginTransaction();
    $ask();
    DB::setDefaultConnection('pgsql');
    DB::statement("set lock_timeout = '100ms'");
    expect($ask)->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('55P03'));

    DB::connection('second')->commit();
    $ask();

    Queue::assertPushedTimes(WriteInsightJob::class, 1);
    expect(Tenants::within($this->workspace, fn () => [Insight::query()->count(), (int) DB::table('usage_counters')->where('metric', 'ai_credits')->sum('value')]))->toBe([1, 1]);
});
