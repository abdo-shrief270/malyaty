<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $this->account = Accounts::make($this->workspace, [], 10000);
    Transactions::expense($this->workspace, $this->account, 700);
    Transactions::income($this->workspace, $this->account, 200);
    Transactions::expense($this->workspace, $this->account, 5, ['status' => 'pending']);
    Accounts::make($this->workspace, [], 300);
    $this->break = fn ($account, int $by) => Tenants::within(Workspace::query()->findOrFail($account->workspace_id), fn () => DB::table('accounts')->where('id', $account->id)->increment('current_balance_amount', $by));
    $this->check = fn (array $options = []): array => [Artisan::call('transactions:check-balances', $options), Artisan::output()];
});

it('is content when every balance is the sum', function () {
    Log::shouldReceive('error')->never();
    expect(($this->check)()[0])->toBe(0);
});

it('reports what is off, without a name, and touches nothing', function () {
    $other = Tenants::workspace();
    $secret = Accounts::make($other, ['name' => 'Secret', 'visibility' => 'private']);
    ($this->break)($this->account, 11);
    ($this->break)($secret, -3);
    Log::shouldReceive('error')->once()->withArgs(fn (string $message, array $context) => $context === ['workspace_id' => $this->workspace->id, 'account_id' => $this->account->id, 'difference' => '-11', 'currency' => 'EGP', 'repaired' => false]);
    Log::shouldReceive('error')->once()->withArgs(fn (string $message, array $context) => $context['account_id'] === $secret->id && $context['difference'] === '3');

    [$code, $output] = ($this->check)();
    expect($code)->toBe(1)->and($output)->toContain($this->account->id)->toContain($secret->id)->not->toContain('Secret')
        ->and(balanceOf($this->account))->toBe(9511);
});

it('repairs when it is asked to, in the workspaces it is asked about', function () {
    $other = Tenants::workspace();
    $theirs = Accounts::make($other);
    ($this->break)($this->account, 11);
    ($this->break)($theirs, 1);

    expect(($this->check)(['--repair' => true, '--workspace' => [$this->workspace->id]])[0])->toBe(0)
        ->and(balanceOf($this->account))->toBe(9500)->and(balanceOf($theirs))->toBe(1)
        ->and(($this->check)(['--workspace' => [$this->workspace->id]])[0])->toBe(0)
        ->and(($this->check)()[0])->toBe(1);
    $log = logOf($this->workspace, $this->account->id)->last();
    expect($log->action)->toBe('account.balance_repaired')->and($log->changes['difference'])->toBe(-11)->and($log->user_id ?? null)->toBeNull();
    Transactions::assertBalanced($this->workspace);
});

it('runs every night', function () {
    Artisan::call('schedule:list');
    expect(Artisan::output())->toContain('transactions:check-balances');
});
