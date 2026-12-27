# Reports

Income and expenses by category, their trend, and the cash flow of the accounts, with the permission `reports.view`. Contract:
`/contracts/openapi/reports.yaml`. Also the widgets `month_summary` and `top_categories` of the dashboard.

## What counts

- Only posted transactions that the acting member may see.
- `base_amount`, the worth in the base currency on the day of the entry. The database adds it up, as text, and it stays a
  decimal string until it leaves as `Money` (`Sums`).
- Transfers are neither income nor expense.
- By category and trend count lines, so a split transaction is in several categories, and with a category filter only its
  matching lines count.

## Adding a report

| Class | What it does |
|---|---|
| `Support\PostedLines` | The base query: posted, visible, in a period, filtered, without transfers, joined to its lines. Group it by whatever the report is about |
| `Support\Period` | Days from and to; the period before, buckets, the limit of five years |
| `Support\Interval` | Month or week, in PHP and in SQL. A week starts on Saturday, and only here |
| `Support\ReportFilters`, `ResolveFilters` | The filters, and how ids of a client become them |
| `Support\Sums` | Reads, adds and shares sums, and turns them into `Money` |
| `Http\Requests\ReportRequest` | Validates the period and the filters |

A report by project (WP-304) is a class like `ByCategory` that groups `PostedLines::in($period, $filters)` by
`transaction_lines.project_id`. It needs no second way to decide what counts.

An id in a filter that does not exist, is in another workspace or is private to somebody else gives the same 422.

## Cash flow

It starts with what the accounts had, adds what each bucket did and ends with what they have. Archived accounts are in it.
Opening balances count on their `opening_on`. Transfers between two accounts of the report cancel out; the ones to any other
account (another member's private one, or every other account when the report is about one) are `moved_in` and `moved_out`.

Everything counts with the worth of its own day, so the buckets add up without a gap. For accounts in the base currency the
end is their balance. For an account in another currency it is not what `GET /accounts` says, which converts the balance with
the rate of today: the difference is what the rates did since.

The worth of a transfer between currencies can come from its other side only. When that side is hidden, the amount seen here is
converted with the rate of its day, as in `Transaction::worthFor()`, so the total does not give away the hidden amount.

An amount in a currency without a rate is left out and named in `missing_currencies`.

## Speed

`Tests/ManyRowsTest.php` runs everything on 50,000 transactions, with and without fresh statistics. Two things keep it fast, and
look odd:

- Joins compare the workspace with `is not distinct from`. With `=`, PostgreSQL without statistics reads all lines of the
  workspace for each transaction, which took half a minute.
- `RatesOfDays` looks up the rates of many days in one query. It repeats the lookup of `ExchangeRates::find()`, and a test holds
  the two together. It belongs in Currency.
