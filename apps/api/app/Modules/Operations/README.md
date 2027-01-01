# Operations

The system page of the super-admin panel: what waits, what failed, whether each service works, and when the timed work last ran.
A platform module. Contract: `/packages/contracts/openapi/operations.yaml`.

- **Nothing private leaves.** A failed job's payload and the message of its exception name people. `Models\FailedTask` gives names of
  classes and what it works out from them, and is the only way to a row of `failed_jobs`. No setting, version or host either.
- **A broken part breaks nothing.** `Support\SystemReport` asks each one by itself, two seconds for each; the reason is in the log.
  Sessions are in Redis too, so when Redis hangs nobody gets as far as this page.
- **Retrying** holds the row until the task is in the queue, so it is queued once, and lets `queue:retry` do the rest.
  The audit log is written first: what is in the queue cannot be taken back.

## What is kept

| Table | Written when |
|---|---|
| `mail_days` | The mailer handed an email over (`MessageSent`). One row a day in UTC, an email for each address: the mail service counts so |
| `timed_tasks` | Timed work ended (`ScheduledTaskFinished`, `ScheduledTaskFailed`), with the whole timetable: a web request does not know the schedule |

## For another module

- Timed work and jobs appear by themselves, under the name of the command or the class. The web needs a text for each (the contract
  lists them).
- A job or an email that does nothing, or harm, when it is run again long after it failed implements `Kernel\Queue\GoesStale`; or it
  looks at that itself when it runs. A test fails until you decide.
- An exception of your own that says that something outside did not answer: add its class to `FailedTask::REASONS`.

`MAIL_DAILY_LIMIT` (100, the free plan of the mail service; empty for none) is only shown and warned about: nothing stops at it.
