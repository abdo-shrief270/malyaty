<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Contacts\Actions\CreateModuleDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Money\Money;
use App\Modules\PeopleLedger\Http\Resources\PersonBalanceResource;
use App\Modules\PeopleLedger\Support\PeopleBalances;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'people_ledger');
    $this->owner = $this->workspace->owner;
    $this->account = Accounts::make($this->workspace, [], 10000000);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->owner, $this->workspace);
    $this->get = fn (string $query = '') => ($this->client)()->getJson("/api/v1/people-balances?{$query}")->assertOk()->assertContract();
    $this->contacts = fn (string $query = '') => array_map(fn (array $row) => $row['contact']['name'], ($this->get)($query)->json('data'));
});

it('says what each person was lent, paid back and still owes, and the other way around', function () {
    [$karim, $hany, $done] = [contactOf($this->workspace, 'Karim'), contactOf($this->workspace, 'Hany'), contactOf($this->workspace, 'Settled up')];
    $lent = loanOf($this->workspace, $karim, $this->account, 500000, data: ['due_on' => '2026-06-01', 'title' => 'For his car']);
    ($this->client)()->postJson("/api/v1/dues/{$lent->id}/settle", ['account_id' => $this->account->id, 'amount' => money(200000)])->assertCreated();
    $owed = loanOf($this->workspace, $karim, null, 80000, 'borrowed', ['due_on' => '2026-03-01']);
    $invoice = Tenants::within($this->workspace, fn () => app(CreateModuleDue::class)->handle(Due::INVOICE, $hany, $hany->id, Due::RECEIVABLE, 'Invoice 7', Money::of(100000, 'EGP')));
    $paid = loanOf($this->workspace, $done, $this->account, 100);
    ($this->client)()->postJson("/api/v1/dues/{$paid->id}/settle", ['account_id' => $this->account->id])->assertCreated();
    Tenants::within($this->workspace, fn () => $done->update(['is_archived' => true]));

    $answer = ($this->get)();
    expect($answer->json('data'))->toBe([
        [
            'contact' => ['id' => $karim->id, 'name' => 'Karim'],
            'receivable' => [
                'remaining_in_base' => money(300000), 'is_converted' => false, 'unconverted_currencies' => [],
                'amounts' => [['amount' => money(500000), 'settled' => money(200000), 'remaining' => money(300000)]],
                'due_on' => '2026-06-01', 'is_overdue' => false, 'count' => 1,
                'dues' => [['id' => $lent->id, 'kind' => 'loan', 'title' => 'For his car', 'amount' => money(500000), 'settled' => money(200000), 'remaining' => money(300000), 'due_on' => '2026-06-01', 'is_overdue' => false]],
            ],
            'payable' => [
                'remaining_in_base' => money(80000), 'is_converted' => false, 'unconverted_currencies' => [],
                'amounts' => [['amount' => money(80000), 'settled' => money(0), 'remaining' => money(80000)]],
                'due_on' => '2026-03-01', 'is_overdue' => true, 'count' => 1,
                'dues' => [['id' => $owed->id, 'kind' => 'loan', 'title' => 'Money borrowed', 'amount' => money(80000), 'settled' => money(0), 'remaining' => money(80000), 'due_on' => '2026-03-01', 'is_overdue' => true]],
            ],
        ],
        [
            'contact' => ['id' => $hany->id, 'name' => 'Hany'],
            'receivable' => [
                'remaining_in_base' => money(100000), 'is_converted' => false, 'unconverted_currencies' => [],
                'amounts' => [['amount' => money(100000), 'settled' => money(0), 'remaining' => money(100000)]],
                'due_on' => null, 'is_overdue' => false, 'count' => 1,
                'dues' => [['id' => $invoice->id, 'kind' => 'invoice', 'title' => 'Invoice 7', 'amount' => money(100000), 'settled' => money(0), 'remaining' => money(100000), 'due_on' => null, 'is_overdue' => false]],
            ],
            'payable' => null,
        ],
    ])->and($answer->json('meta.totals.receivable'))->toBe(['amount' => money(600000), 'remaining' => money(400000)])
        ->and($answer->json('meta.totals.payable'))->toBe(['amount' => money(80000), 'remaining' => money(80000)]);

    // The widget is the first page of it.
    $widget = ($this->client)()->getJson('/api/v1/dashboard?keys=people_balances')->assertOk()->assertContract()->json('widgets.0.data');
    expect($widget)->toBe($answer->json());
    $blind = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Blind', ['people_ledger.view']));
    expect(($this->client)($blind)->getJson('/api/v1/dashboard?keys=people_balances')->assertOk()->json('widgets.0'))->toBe(['key' => 'people_balances', 'data' => null]);
});

it('puts who has the most open first, whatever the currency, and pages by it', function () {
    Rates::feed('2026-03-15', ['EGP' => '50', 'KWD' => '0.3']);
    // 100 pounds, 3 dollars or 150 pounds, 1 dinar or 166.67 pounds, both sides of 80, and yen that have no rate.
    foreach (['A pounds' => [10000, 'EGP'], 'B dollars' => [300, 'USD'], 'C dinars' => [1000, 'KWD'], 'E yen' => [999999, 'JPY']] as $name => [$amount, $currency]) {
        loanOf($this->workspace, contactOf($this->workspace, $name), null, data: ['amount' => Money::of($amount, $currency)]);
    }
    $both = contactOf($this->workspace, 'D both');
    loanOf($this->workspace, $both, null, 8000);
    loanOf($this->workspace, $both, null, 8000, 'borrowed');

    $order = ['C dinars', 'D both', 'B dollars', 'A pounds', 'E yen'];
    expect(($this->contacts)())->toBe($order)->and(($this->contacts)('sort=name'))->toBe(['A pounds', 'B dollars', 'C dinars', 'D both', 'E yen']);
    foreach (['' => $order, 'sort=name' => ['A pounds', 'B dollars', 'C dinars', 'D both', 'E yen']] as $sort => $names) {
        [$seen, $cursor] = [[], ''];
        do {
            $page = ($this->get)("limit=2&{$sort}&cursor={$cursor}");
            array_push($seen, ...array_map(fn (array $row) => $row['contact']['name'], $page->json('data')));
        } while (($cursor = $page->json('meta.next_cursor')) !== null);
        expect($seen)->toBe($names);
    }
    $sides = collect(($this->get)()->json('data'))->keyBy('contact.name');
    expect($sides['C dinars']['receivable'])->toMatchArray(['remaining_in_base' => money(16667), 'is_converted' => true, 'unconverted_currencies' => []])
        ->and($sides['E yen']['receivable'])->toMatchArray(['remaining_in_base' => money(0), 'is_converted' => false, 'unconverted_currencies' => ['JPY']])
        ->and(($this->get)()->json('meta.totals.unconverted_currencies'))->toBe(['JPY']);

    foreach (['sort=amount', 'cursor=x', 'limit=0', 'cursor='.base64_encode('{"name_key":"x","_pointsToNextItems":true}')] as $bad) {
        ($this->client)()->getJson("/api/v1/people-balances?{$bad}")->assertApiError(422, 'validation_failed')->assertContract();
    }
    // One the database cannot read, in a savepoint because it ends the transaction it is in.
    $forged = new Request(['cursor' => base64_encode('{"open_dues.worth":"x","contacts.id":"y","_pointsToNextItems":true}')]);
    expect(fn () => Tenants::within($this->workspace, fn () => DB::transaction(fn () => CursorPage::respond(app(PeopleBalances::class)->contacts(), $forged, PersonBalanceResource::class)), as: $this->owner))
        ->toThrow(fn (ApiException $e) => expect($e->status)->toBe(422));
});

it('shows the first five dues of each side and adds up all of them', function () {
    $contact = contactOf($this->workspace);
    foreach ([null, '2026-05-07', '2026-05-01', '2026-05-03', null, '2026-05-02', '2026-05-04'] as $n => $day) {
        loanOf($this->workspace, $contact, null, 100 + $n, data: ['due_on' => $day, 'title' => "Loan {$n}"]);
    }
    loanOf($this->workspace, $contact, null, data: ['amount' => Money::of(5, 'USD')]);
    $side = ($this->get)()->json('data.0.receivable');
    expect(array_column($side['dues'], 'title'))->toBe(['Loan 2', 'Loan 5', 'Loan 3', 'Loan 6', 'Loan 1'])
        ->and($side['count'])->toBe(8)->and($side['due_on'])->toBe('2026-05-01')
        ->and(array_column($side['amounts'], 'remaining'))->toBe([money(721), money(5, 'USD')]);
});
