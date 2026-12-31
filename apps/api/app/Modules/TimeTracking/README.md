# Time tracking

Time members worked on projects (WP-204). Contract: `/packages/contracts/openapi/time_tracking.yaml`. Requires `projects`, and
comes on by itself with the first project by the hour (`auto_enable_on`).

Other modules do not use its classes. They ask Projects' `Support\BillableWork`, for which `Support\TimeOfProjects` answers:
minutes by project, and the entries that go on an invoice.

## Rules

- An entry belongs to who worked. Everybody with `time_tracking.view` sees all; without `manage` one changes only one's own.
- Time on an invoice, a draft included, stays as it is (`409 time_entry_invoiced`). Which time that is only invoicing knows:
  `BillableWork::invoicesOfTime()` and `whereInvoiced()`.
- An entry has no price. The rate is that of the project when the time goes on an invoice, and `not_invoiced_worth` is
  calculated with the rate of today. Without `projects.view` it is null, as it would tell the rate.

## Lock order

A change or a deletion locks the entry `for update` and then looks whether an invoice has it. An invoice that takes time on locks
the entries `for share` first (`TimeOfProjects::hold()`, by id) and links them after. So one of the two always sees what the other
did. A change can wait for the project after that (`for key share`), which nobody holds against it but a deletion of the project,
and that one waits for no entry. Where entries stand among the other rows is in the README of Projects.
