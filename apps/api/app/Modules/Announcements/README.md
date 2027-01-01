# Announcements

A line at the top of the app, for news or planned work. The panel writes it, and a person sees the newest one that is for them
until they close it. A platform module. Contract: `/packages/contracts/openapi/announcements.yaml`.

- Nothing stores a state: `Announcement::state()` works it out from `published_at`, `starts_at` and `ends_at`. Several can show at
  once; the one that began to show last wins, and the next one appears when that is closed. One that is ended while it is planned
  ends before it starts.
- Who it is for is decided when somebody asks, by the persona of the open workspaces they are an active member of.
- `opens` is a page of the app (`/app/invoices`), never an address elsewhere.
- A super-admin who acts as a user sees it, and can neither count as having seen it nor close it.
- `announcement_people` says who saw and who closed one; the panel only sees how many. The rows go with the account, so the
  numbers get smaller by that person. They are not in the copy of a person's data (AccountData): they only say what we showed them,
  as the days in `product_events`, which are not in it either.
