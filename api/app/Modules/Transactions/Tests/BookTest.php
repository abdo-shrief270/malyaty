<?php

use App\Modules\Accounts\Actions\UpdateAccount;
use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Actions\CreateTransaction;
use App\Modules\Transactions\Actions\DeleteTransaction;
use App\Modules\Transactions\Actions\PostTransaction;
use App\Modules\Transactions\Actions\UpdateTransaction;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Events\TransactionEffectChanged;
use App\Modules\Transactions\Events\TransactionPosted;
use App\Modules\Transactions\Support\TransactionBook;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/Helpers.php';

// Many changes as one, with savepoints of the caller in between.
beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->account = Accounts::make($this->workspace, [], 10000);
    $this->other = Accounts::make($this->workspace, [], 10000);
    $this->together = fn (Closure $work) => Tenants::within($this->workspace, fn () => app(TransactionBook::class)->together($work), as: $this->workspace->owner);
    $this->create = fn (int $amount) => app(CreateTransaction::class)->handle(['type' => 'expense', 'account_id' => $this->account->id, 'amount' => Money::of($amount, 'EGP')]);
    // Does the work in a savepoint of its own, takes it back and goes on.
    $this->undone = function (Closure $work, ?Throwable $why = null): void {
        try {
            DB::transaction(function () use ($work, $why) {
                $work();
                throw $why ?? new RuntimeException('undone');
            });
        } catch (RuntimeException|DeadlockException) {
        }
    };
    $this->effects = [];
    Event::listen(TransactionEffectChanged::class, function (TransactionEffectChanged $event) {
        $this->effects[] = [$event->before?->change->amount, $event->after?->change->amount];
    });
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

it('forgets what a savepoint of the caller takes back', function () {
    $posted = 0;
    Event::listen(TransactionPosted::class, function () use (&$posted) {
        $posted++;
    });
    ($this->together)(function () {
        ($this->create)(100);
        ($this->undone)(fn () => ($this->create)(200));
        // Two deep, where the inner one had ended well.
        ($this->undone)(function () {
            DB::transaction(fn () => ($this->create)(300));
            ($this->undone)(fn () => ($this->create)(350));
            app(TransactionBook::class)->together(fn () => ($this->create)(400));
        });
        // The one way of undoing a savepoint for which the framework fires no event.
        ($this->undone)(fn () => ($this->create)(500), new RuntimeException('deadlock detected'));
        ($this->create)(600);
    });
    expect(balanceOf($this->account))->toBe(9300)->and($this->effects)->toBe([[null, -100], [null, -600]])->and($posted)->toBe(2);
});

it('takes back a change of a transaction that was there', function (Closure $change) {
    $id = Transactions::expense($this->workspace, $this->account, 1000)->id;
    [$out] = Transactions::transfer($this->workspace, $this->account, $this->other, 2000);
    $this->effects = [];
    ($this->together)(function () use ($id, $out, $change) {
        foreach ([$id, $out->id] as $one) {
            ($this->undone)(fn () => $change(stored($this->workspace, $one)));
        }
    });
    expect([balanceOf($this->account), balanceOf($this->other)])->toBe([7000, 12000])->and($this->effects)->toBe([]);

    // The next change starts from what is stored, not from what was taken back.
    ($this->together)(function () use ($id, $change) {
        app(UpdateTransaction::class)->handle(stored($this->workspace, $id), ['amount' => Money::of(1500, 'EGP')]);
        ($this->undone)(fn () => $change(stored($this->workspace, $id)));
        app(UpdateTransaction::class)->handle(stored($this->workspace, $id), ['description' => 'x']);
        app(UpdateTransaction::class)->handle(stored($this->workspace, $id), ['amount' => Money::of(1600, 'EGP')]);
    });
    expect(balanceOf($this->account))->toBe(6400)->and($this->effects)->toBe([[-1000, -1500], [-1500, -1600]])
        ->and(stored($this->workspace, $id)->only(['status', 'description']))->toBe(['status' => 'posted', 'description' => 'x']);
})->with([
    'void' => [fn ($transaction) => app(VoidTransaction::class)->handle($transaction, 'x')],
    'edit' => [fn ($transaction) => app(UpdateTransaction::class)->handle($transaction, ['amount' => Money::of(5000, 'EGP')])],
]);

it('takes back what a listener does and undoes', function () {
    $did = false;
    Event::listen(TransactionEffectChanged::class, function () use (&$did) {
        if (! $did) {
            $did = true;
            ($this->undone)(fn () => ($this->create)(3));
            ($this->create)(5);
        }
    });
    Transactions::expense($this->workspace, $this->account, 50);
    expect(balanceOf($this->account))->toBe(9945)->and($this->effects)->toBe([[null, -50], [null, -5]]);
});

it('leaves nothing for the next job when it fails', function () {
    $draft = Transactions::expense($this->workspace, $this->account, 100, ['status' => 'draft']);
    // A worker that resolves its Actions once keeps the book too.
    [$book, $post] = [app(TransactionBook::class), app(PostTransaction::class)];
    $run = fn (Closure $work) => Tenants::within($this->workspace, fn () => $book->together($work), as: $this->workspace->owner);
    expect(fn () => $run(function () use ($post, $draft) {
        $post->handle($draft);
        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class, 'boom');
    $run(fn () => null);
    expect(balanceOf($this->account))->toBe(10000)->and($this->effects)->toBe([])->and(stored($this->workspace, $draft)->status)->toBe('draft');
});

it('reads a row once and hands out copies of it', function () {
    $draft = Transactions::expense($this->workspace, $this->account, 100, ['status' => 'draft']);
    [$out, $in] = Transactions::transfer($this->workspace, $this->account, $this->other, 100, ['status' => 'draft']);
    $member = Tenants::member($this->workspace);
    ($this->together)(function () use ($draft, $out, $in, $member) {
        $book = app(TransactionBook::class);
        $first = $book->lock([$draft->id, $out->id]);
        // What somebody does to theirs is nothing to the next one.
        $first[$draft->id]->description = 'mine';
        $first[$draft->id]->lines[0]->amount = 5;
        DB::enableQueryLog();
        $second = $book->lock([$out->id, $draft->id, $in->id]);
        expect(DB::getQueryLog())->toBe([])->and(array_keys($second))->toEqualCanonicalizing([$draft->id, $out->id, $in->id])
            ->and($second[$draft->id]->isDirty())->toBeFalse()->and($second[$draft->id]->lines[0]->amount)->toBe(100)
            ->and($second[$out->id]->legs->firstWhere('id', $in->id))->toBe($second[$in->id]);
        DB::disableQueryLog();

        // Changed ones are read again.
        app(PostTransaction::class)->handle($draft);
        expect($book->lock([$draft->id])[$draft->id]->status)->toBe('posted');
        app(DeleteTransaction::class)->handle($out);
        expect($book->lock([$out->id, $in->id]))->toBe([]);

        // And so is what follows an account that is hidden meanwhile.
        app(UpdateAccount::class)->handle($this->account, ['visibility' => 'private']);
        expect($book->lock([$draft->id])[$draft->id]->owner_user_id)->toBe($this->workspace->owner_id);
        Tenants::within($this->workspace, fn () => expect($book->lock([$draft->id]))->toBe([]), as: $member);
        Tenants::within(Tenants::workspace($this->workspace->owner), fn () => expect($book->lock([$draft->id]))->toBe([]), as: $this->workspace->owner);
    });
});
