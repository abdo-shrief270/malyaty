<?php

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// The safety net under the application scope, asked with raw queries as a plain database role.
beforeEach(function () {
    $this->first = Tenants::workspace();
    $this->second = Tenants::workspace();
    Rates::feed('2026-03-05', ['EGP' => '50']);
    Rates::override($this->first, '2026-03-05', 'USD', 'EGP', '55');
    Rates::override($this->second, '2026-03-05', 'USD', 'EGP', '66');
    $this->context = app(WorkspaceContext::class);
    $this->row = fn (?string $workspaceId, array $change = []) => $change + [
        'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $workspaceId, 'rate_on' => '2026-03-04', 'base' => 'USD', 'quote' => 'EGP', 'rate' => '1.5', 'source' => 'manual',
    ];
    RestrictedDatabaseRole::assume();
});

it('has row-level security forced', function () {
    $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', ['exchange_rates']);

    expect($flags->relrowsecurity)->toBeTrue()->and($flags->relforcerowsecurity)->toBeTrue();
});

it('shows a workspace the feed and its own rates only', function () {
    $rates = fn () => DB::table('exchange_rates')->orderBy('rate')->pluck('rate')->all();

    expect($rates())->toBe(['50.00000000'])
        ->and($this->context->runAs($this->first, $rates))->toBe(['50.00000000', '55.00000000'])
        ->and($this->context->runAs($this->second, $rates))->toBe(['50.00000000', '66.00000000'])
        // The lookup works for a plain role.
        ->and($this->context->runAs($this->second, fn () => app(ExchangeRates::class)->rate('USD', 'EGP', '2026-03-05')->rate))->toBe('66.00000000');
});

it('lets a workspace change neither the feed nor the rates of another', function () {
    $this->context->runAs($this->first, function () {
        expect(DB::table('exchange_rates')->where('rate', '<>', '55')->update(['rate' => '9']))->toBe(0)
            ->and(DB::table('exchange_rates')->where('rate', '<>', '55')->delete())->toBe(0)
            ->and(DB::table('exchange_rates')->update(['rate' => '56']))->toBe(1);
    });
});

it('lets a workspace write no row for the feed or for another', function (?string $owner) {
    $workspaceId = $owner === null ? null : $this->{$owner}->id;

    expect(fn () => $this->context->runAs($this->first, fn () => DB::transaction(fn () => DB::table('exchange_rates')->insert(($this->row)($workspaceId)))))
        ->toThrow(QueryException::class, 'row-level security');
})->with(['the feed' => [null], 'another workspace' => ['second']]);

it('does not store the same day and pair of the feed twice', function () {
    expect(fn () => $this->context->withoutTenancy(fn () => DB::transaction(fn () => DB::table('exchange_rates')->insert(($this->row)(null, ['rate_on' => '2026-03-05'])))))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('does not store two overrides for a pair, in the two directions either', function () {
    expect(fn () => $this->context->runAs($this->first, fn () => DB::transaction(fn () => DB::table('exchange_rates')
        ->insert(($this->row)($this->first->id, ['rate_on' => '2026-03-05', 'base' => 'EGP', 'quote' => 'USD'])))))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('stores no rate that is zero or of a currency to itself', function (array $change) {
    expect(fn () => $this->context->runAs($this->first, fn () => DB::transaction(fn () => DB::table('exchange_rates')->insert(($this->row)($this->first->id, $change)))))
        ->toThrow(QueryException::class, 'check constraint');
})->with([[['rate' => '0']], [['rate' => '-1']], [['base' => 'EGP']]]);
