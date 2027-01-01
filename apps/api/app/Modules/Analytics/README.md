# Analytics

How many people come, how far they get, who comes back and what they use, for the super-admin panel (WP-604). A platform
module: always on. Contract: `/packages/contracts/openapi/analytics.yaml`.

## What is kept

One table, `product_events`. A row says that a person used the app on a day (`app.used`), or a module in a workspace
(`module.used`). It holds only a day and a module, beside who and where: `occurred_at` is the start of the day, not the
moment, and nothing of what they recorded or typed is in it. That is why it is not in the copy of their data that a person
can ask for (AccountData). Rows go with the person, with the workspace, and after 400 days (`analytics:prune`, every night).

| Written by | When |
|---|---|
| `Http\Middleware\RecordUseOfRequest`, on every API route after the answer | A signed-in request that worked: `app.used`. One that is no `GET`, on a route of a feature module in a workspace: `module.used` too |
| `POST /events` | A client says that a screen was opened: `module.used`, if the module is on in that workspace |

Never for a super-admin who acts as a user. The cache remembers what was written, so a person costs a query a day and one
for each module; `once_key` is unique, so a cache that forgets changes nothing.

## For another module

- Nothing to do to be counted: the middleware sees from the namespace of the controller whose route it is.
- Something else to count for the panel: use `Support\Days`, so that every number there means the same day. Go from day to
  day with `Days::add()`: in Cairo one day a year has no midnight.
- What support did while it acted as somebody is not that person's: `Support\Activity::recorded()` asks the activity log.
