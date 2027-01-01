# Reports

Income and expenses by category, their trend, and the cash flow of the accounts, with the permission `reports.view`. Contract:
`/packages/contracts/openapi/reports.yaml`. Also the widgets `month_summary` and `top_categories` of the dashboard.

## What counts

- Only posted transactions that the acting member may see.
- `base_amount`, the worth in the base currency on the day of the entry. The database adds it up, as text, and it stays a
  decimal string until it leaves as `Money` (`Sums`).
- Transfers are neither income nor expense.
- Neither is what is recorded in a category that does not count (`SystemCategories::notCounted()`: money lent, borrowed, paid
  back, paid for others). No report has those lines, only a filter on that very category shows them. The cash flow has them as
  `loans_in` and `loans_out`.
- By category and trend count lines, so a split transaction is in several categories, and with a category filter only its
  matching lines count.

## Adding a report

| Class | What it does |
|---|---|
| `Support\PostedLines` | The base query: posted, visible, in a period, filtered, without transfers and what does not count, joined to its lines. Group it by whatever the report is about |
| `Support\ManyRows` | Runs such a query. Always use it: see Speed |
| `Support\Period` | Days from and to; the period before, buckets, the limit of five years |
| `Support\Interval` | Month or week, in PHP and in SQL. A week starts on Saturday, and only here |
| `Support\ReportFilters`, `ResolveFilters` | The filters, and how ids of a client become them |
| `Support\Sums` | Reads, adds and shares sums, and turns them into `Money` |
| `Http\Requests\ReportRequest` | Validates the period and the filters |

A report by something else is a `ReportGroup`, see below. It needs no second way to decide what counts.

An id in a filter that does not exist, is in another workspace or is private to somebody else gives the same 422.
Filters are `filter[...]`, as in the list of transactions. One that only another report has is refused, one that none has is
ignored. `type` is a parameter of by-category, which is always about one type, and a filter of the trend.

`Period::previous($today)` says what a period is compared with: whole months with whole months, one that is not over with the
same days until today, the others with as many days before.

## The report a member puts together

`Support\CustomReport` answers `POST /reports/custom`, and `/reports/projects` and `/reports/cost-centers`, which are the same
with a fixed question. It has no sums of its own: categories are those of `ByCategory`, months those of `Trend`, and the rest is
`PostedLines` grouped by a column. What only changed hands is in `not_counted` (`HandedOver`).

What it can be grouped by is registered with `Support\ReportGroups`. A module that puts its own id on lines adds it in its
provider, as Projects and CostCenters do, and the web offers it without a change:

    $this->app->make(ReportGroups::class)->register(new ReportGroup(
        'branch', 'branches::reports.group', 'branches::reports.none', 'transaction_lines.branch_id',
        fn (array $ids): array => Branch::query()->whereKey($ids)->pluck('name', 'id')->all(),
        ['branches.view', 'transactions.view'], 'branches'));

Ids that get no name there, because the member may not see them, end up in one line "Others".

## Files

`POST /reports/export` keeps the question in `exports`, and `Jobs\BuildExportJob` makes the file. A report that can be saved is a
`Files\ReportFile`, registered with `Files\ReportFiles`: its rules, its question (which also says who may have it; asked when it is
asked for, made and downloaded) and a `ReportTable`, which the three writers turn into PDF, Excel or CSV. The file lies in the
folder of the workspace on the attachments disk, and `reports:prune-exports` deletes it at night after 24 hours. Limits are in
`config/reports.php`.

What is in a file goes with the right to see it. `question()` keeps what the file says (`named`, and `parts` of net worth) and refuses
when one of these is not the member's to see any more. When an account or a holding turns private, `Actions\WithdrawExports` takes the
files of the others back inside the same transaction, also the one that is being made: `Support\ExportTurns` and the row of the export
keep the two apart. The path is on the row before the file is on the disk, so none is ever left that no row knows.

A CSV is safe as well where a spreadsheet splits it at semicolons: every line goes through `Files\CsvLine`, those of AccountData too.

A cell that somebody typed is `Kind::Text`, and the writers keep a spreadsheet from running it. Amounts are never floats, in
Excel neither: they are written as decimal text into the XML.

## Cash flow

Two kinds of numbers. What the accounts had and have is their balance in their own currency at the end of a day, valued at the
rate of that day (of today when the day is to come). What came in, went out and moved counts with `base_amount`, as in the
other reports, and an opening balance on its `opening_on` with the rate of that day. For a foreign account the two do not meet,
and the rest is `rate_difference`, in each bucket and in total:

    start + opening + income - expense + loans in - loans out + moved in - moved out + rate difference = end

So a bucket starts with what the one before ended with, and the end of a period that ends today or later is the net worth of
`GET /accounts`, archived accounts included. `CashFlow::valued()` repeats the rules of `AccountTotals` for that, and
`Tests/CashFlowPropertyTest.php` holds the two together.

Transfers between two accounts of the report cancel out; the ones to any other account (another member's private one, or every
other account when the report is about one) are `moved_in` and `moved_out`.

The worth of a transfer between currencies can come from its other side only. When that side is hidden, the amount seen here is
converted with the rate of its day, as in `Transaction::worthFor()`, so neither the moves nor `rate_difference` give away the
hidden amount.

A balance, an opening balance or such a transfer without a rate for its day is left out and its currency named in
`missing_currencies`. `rate_difference` takes up what is left out, so the sum still holds.

## Speed

`Tests/ManyRowsTest.php` runs everything on 50,000 transactions, with and without fresh statistics. Two things keep it fast, and
look odd:

- Every query over transactions runs inside `ManyRows::read()`. It keeps PostgreSQL from reading one table again for each row
  of the other, which it chose with old statistics (an import into a table that was empty) and which took over ten minutes.
- `RatesOfDays` looks up the rates of many days in one query. It repeats the lookup of `ExchangeRates::find()`, and a test holds
  the two together. It belongs in Currency.
