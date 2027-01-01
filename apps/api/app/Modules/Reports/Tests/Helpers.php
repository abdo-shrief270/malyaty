<?php

use App\Modules\Accounts\Models\Account;
use App\Modules\Auth\Models\User;
use App\Modules\Categories\Actions\EnsureSystemCategory;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\SystemCategories;
use App\Modules\Categories\Support\SystemCategory;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use Illuminate\Support\Carbon;
use Tests\TestCase;

require_once __DIR__.'/../../Transactions/Tests/Helpers.php';

/**
 * What a report says to somebody.
 *
 * @return array<string, mixed>
 */
function reportFor(TestCase $test, Workspace $workspace, User $user, string $report, array $query = []): array
{
    return Tenants::as($test, $user, $workspace)->getJson("/api/v1/reports/{$report}?".http_build_query($query))->assertOk()->assertContract()->json('data');
}

/** @return array<string, mixed>|null */
function widgetFor(TestCase $test, Workspace $workspace, User $user, string $key): ?array
{
    return Tenants::as($test, $user, $workspace)->getJson("/api/v1/dashboard?keys={$key}")->assertOk()->assertContract()->json('widgets.0.data');
}

/**
 * The entries of a report by category as [name => [amount, share, own amount, [child => amount]]].
 *
 * @param  list<array<string, mixed>>  $entries
 * @return array<string, array<int, mixed>>
 */
function namedEntries(array $entries): array
{
    $named = [];
    foreach ($entries as $entry) {
        $named[$entry['category']['name'] ?? '-'] = [
            $entry['amount']['amount'], $entry['share'], $entry['own_amount']['amount'],
            array_combine(array_map(fn (array $child) => $child['category']['name'], $entry['children']), array_map(fn (array $child) => $child['amount']['amount'], $entry['children'])),
        ];
    }

    return $named;
}

/**
 * The amounts of buckets without their currency.
 *
 * @param  array<string, mixed>  $numbers
 * @return array<string, int>
 */
function amountsOf(array $numbers): array
{
    return array_map(fn (array $money): int => $money['amount'], array_filter($numbers, is_array(...)));
}

/** The keys the reports are tested with. No module of the core has a category that does not count. */
const HANDED = ['test_lent', 'test_borrowed'];

/** The category of a workspace for money that only changes hands. */
function handedOver(Workspace $workspace, string $key = 'test_lent'): Category
{
    $system = app(SystemCategories::class);
    if ($system->find($key) === null) {
        $system->define(new SystemCategory($key, $key === 'test_lent' ? 'expense' : 'income', 'categories::defaults.taxes', 'receipt', '#525E76', isCounted: false));
    }

    return Tenants::within($workspace, fn () => app(EnsureSystemCategory::class)->handle($key));
}

/**
 * The reports counted again in PHP, from the rows as they are stored, one by one and without any code of the module. For the
 * property test only.
 */
final class Recount
{
    /** @var list<Transaction> */
    private array $transactions;

    /** @var list<Account> */
    private array $accounts;

    /** @var array<string, Category> */
    private array $categories;

    /** @var list<string> ids of the categories that do not count */
    private array $handed;

    /** @param  Closure(string $currency, string $day, int $amount): int  $rate  what an amount is in the base currency */
    public function __construct(private readonly Workspace $workspace, private readonly User $user, private readonly Closure $rate)
    {
        Tenants::within($workspace, function (): void {
            $this->transactions = Transaction::query()->with(['lines', 'legs', 'tags'])->get()->all();
            $this->accounts = Account::query()->get()->all();
            $this->categories = Category::query()->get()->keyBy('id')->all();
            $this->handed = array_keys(array_filter($this->categories, fn (Category $category) => in_array($category->system_key, HANDED, true)));
        });
    }

    private function sees(Transaction|Account $row): bool
    {
        return $row->visibility === 'workspace' || $row->owner_user_id === $this->user->id;
    }

    /** @return iterable<array{Transaction, TransactionLine}> */
    private function lines(string $from, string $to, array $filters): iterable
    {
        $of = fn (?string $id): array => $id === null ? [] : [$id, $this->categories[$id]->parent_id];
        foreach ($this->transactions as $row) {
            if ($row->status !== 'posted' || $row->type === 'transfer' || ! $this->sees($row) || $row->occurred_on < $from || $row->occurred_on > $to
                || (isset($filters['type']) && $row->type !== $filters['type'])
                || (isset($filters['account_id']) && $row->account_id !== $filters['account_id'])
                || (isset($filters['contact_id']) && $row->contact_id !== $filters['contact_id'])
                || (isset($filters['tag_id']) && ! $row->tags->contains('id', $filters['tag_id']))) {
                continue;
            }
            foreach ($row->lines as $line) {
                if (isset($filters['category_id']) ? in_array($filters['category_id'], $of($line->category_id), true) : ! in_array($line->category_id, $this->handed, true)) {
                    yield [$row, $line];
                }
            }
        }
    }

    /** @return array{int, array<string, int>, array<string, int>} the total, by parent and by category, '' for none */
    public function byCategory(string $from, string $to, array $filters): array
    {
        $total = 0;
        $parents = $all = [];
        foreach ($this->lines($from, $to, $filters) as [, $line]) {
            $id = (string) $line->category_id;
            $parent = $id === '' ? '' : ($this->categories[$id]->parent_id ?? $id);
            $total += $line->base_amount;
            $parents[$parent] = ($parents[$parent] ?? 0) + $line->base_amount;
            $all[$id] = ($all[$id] ?? 0) + $line->base_amount;
        }

        return [$total, $parents, $all];
    }

    /** @return array{income: int, expense: int, net: int} */
    public function trend(string $from, string $to, array $filters): array
    {
        $sums = ['income' => 0, 'expense' => 0];
        foreach ($this->lines($from, $to, $filters) as [$row, $line]) {
            $sums[$row->type] += $line->base_amount;
        }

        return [...$sums, 'net' => $sums['income'] - $sums['expense']];
    }

    /** What the accounts have at the end of a day, at the rate of that day. */
    private function balances(string $day, Closure $isIn): int
    {
        $worth = 0;
        foreach ($this->accounts as $account) {
            if (! $isIn($account->id)) {
                continue;
            }
            $balance = $account->opening_on->toDateString() <= $day ? $account->opening_balance->amount : 0;
            foreach ($this->transactions as $row) {
                if ($row->account_id === $account->id && $row->status === 'posted' && $row->occurred_on <= $day) {
                    $balance += $row->direction === 'in' ? $row->amount->amount : -$row->amount->amount;
                }
            }
            $worth += ($this->rate)($account->currency, $day, $balance);
        }

        return $worth;
    }

    /** @return array<string, int> */
    public function cashFlow(string $from, string $to, ?string $accountId): array
    {
        $isIn = fn (string $id): bool => ($accountId === null || $accountId === $id)
            && array_any($this->accounts, fn (Account $account) => $account->id === $id && $this->sees($account));
        $flow = array_fill_keys(['start_balance', 'opening_balances', 'income', 'expense', 'loans_in', 'loans_out', 'moved_in', 'moved_out', 'rate_difference', 'end_balance'], 0);
        $flow['start_balance'] = $this->balances(Carbon::parse($from)->subDay()->toDateString(), $isIn);
        $flow['end_balance'] = $this->balances($to, $isIn);
        $flow['rate_difference'] = $flow['end_balance'] - $flow['start_balance'];
        $count = function (string $day, string $kind, int $amount, int $sign) use (&$flow, $from, $to): void {
            if ($from <= $day && $day <= $to) {
                $flow[$kind] += $amount;
                $flow['rate_difference'] -= $sign * $amount;
            }
        };
        foreach ($this->accounts as $account) {
            if ($isIn($account->id)) {
                $worth = ($this->rate)($account->currency, $account->opening_on->toDateString(), $account->opening_balance->amount);
                $count($account->opening_on->toDateString(), 'opening_balances', $worth, 1);
            }
        }
        foreach ($this->transactions as $row) {
            if ($row->status !== 'posted' || ! $isIn($row->account_id)) {
                continue;
            }
            if ($row->type !== 'transfer') {
                [$loans, $sign] = $row->type === 'income' ? ['loans_in', 1] : ['loans_out', -1];
                foreach ($row->lines as $line) {
                    $count($row->occurred_on, in_array($line->category_id, $this->handed, true) ? $loans : $row->type, $line->base_amount, $sign);
                }

                continue;
            }
            $other = $row->legs->firstWhere('id', '<>', $row->id);
            if (! $isIn($other->account_id)) {
                // The app's own rule for a single transaction, which has its own tests.
                $worth = Tenants::within($this->workspace, fn () => $row->worthFor($this->user))?->amount ?? ($this->rate)($row->currency, $row->occurred_on, $row->amount->amount);
                $count($row->occurred_on, $row->direction === 'in' ? 'moved_in' : 'moved_out', $worth, $row->direction === 'in' ? 1 : -1);
            }
        }

        return $flow;
    }
}

/**
 * What the report a member puts together says to somebody.
 *
 * @param  array<string, mixed>  $question
 * @return array<string, mixed>
 */
function customReport(TestCase $test, Workspace $workspace, User $user, array $question): array
{
    return Tenants::as($test, $user, $workspace)->postJson('/api/v1/reports/custom', $question)->assertOk()->assertContract()->json('data');
}

/**
 * Its entries as [name => amount].
 *
 * @param  array<string, mixed>  $report
 * @return array<string, int>
 */
function customEntries(array $report): array
{
    return array_combine(array_column($report['entries'], 'name'), array_map(fn (array $entry): int => $entry['amount']['amount'], $report['entries']));
}

/**
 * A file somebody asked for, made at once.
 *
 * @param  array<string, mixed>  $question
 */
function reportFileFor(TestCase $test, Workspace $workspace, User $user, array $question, string $language = 'en'): string
{
    $id = Tenants::as($test, $user, $workspace)->postJson('/api/v1/reports/export', ['report' => 'custom', ...$question], ['Accept-Language' => $language])->assertStatus(202)->assertContract()->json('data.id');
    Tenants::as($test, $user, $workspace)->getJson("/api/v1/exports/{$id}")->assertOk()->assertContract()->assertJsonPath('data.status', 'ready');

    return Tenants::as($test, $user, $workspace)->get("/api/v1/exports/{$id}/download")->assertOk()->streamedContent();
}

/**
 * The cells of the one sheet of a workbook, each with its value and its style, by row and column.
 *
 * @return array{array<int, array<string, array{string, int}>>, string} and the XML of the sheet
 */
function reportSheet(string $file): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'sheet-');
    file_put_contents($path, $file);
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    for ($part = 0; $part < $zip->numFiles; $part++) {
        // Each part is XML that parses.
        expect(simplexml_load_string((string) $zip->getFromIndex($part)))->not->toBeFalse();
    }
    $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    unlink($path);
    $rows = [];
    foreach (simplexml_load_string($xml)->sheetData->row as $row) {
        foreach ($row->c as $cell) {
            $rows[(int) $row['r']][substr((string) $cell['r'], 0, 1)] = [isset($cell->is) ? (string) $cell->is->t : (string) $cell->v, (int) $cell['s']];
        }
    }

    return [$rows, $xml];
}
