# Calendar

What is to come and what was recorded, by day, and feeds that the calendar of a phone follows (WP-303). Contract:
`/packages/contracts/openapi/calendar.yaml`. No other module uses it.

What is to come is that of the forecast (`Forecast\Support\Ahead`), also while the module `forecast` is off. Forecast is not in `requires`, because that would
switch the calendar off together with it: a named exception to golden rule 5.

## The days

- From today on what is to come, and under today what is late. Before that, and today, the posted transactions.
- Five entries of a day at most, first what is to come, then the biggest. `more` counts the others.
- A transfer as in the forecast: the side in the accounts that count, unless both are in them.

## Feeds

- **The address is the key.** `GET /ics/{token}` needs nothing else. The token is the id of the workspace and 40 random letters. It is in the answer to
  `POST /calendar-feeds` once, and only its sha256 is stored. That route must never be `idempotent`, which would store the answer.
- **The token only says which feed it is.** `Support\FeedAccess` asks each time whether the member who made it is active and may read the calendar, whether the
  user is not suspended and whether the module is on. The feed shows what they may see at that moment. Everything else is one and the same `404`.
- **It goes with the membership** (`member_id`): who leaves and comes back makes a new one.
- **It ends with a new password** and when the user is signed out everywhere, in all their workspaces (`Actions\EndFeeds`, told by `Auth\Events\AccessRevoked`).
- **Amounts are off** unless the member asks for them, because the company that runs their calendar reads the feed.
- **Support makes none** while it acts as a user: the address would outlast that.
- **Events keep their UID**: an occurrence by its own id, also when it waits as a transaction or is recorded. They stand on the day that was planned. What is
  late for more than a month is not in it.
- `Support\ICalendar` writes the text (RFC 5545). The same content on the same day is the same text, so that `ETag` works.
- **The token in logs**: the application logs no paths, also when a feed fails. The Caddy of `infra/deploy` takes it out of its log. Any other proxy in front must not
  log the paths under `/api/v1/ics/`.

## Lock order

A new feed takes a turn for its member in the workspace first, so that there are never more than ten.
