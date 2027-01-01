import type { FailedTask, SystemReport } from '#layers/operations/app/types/operations'

const id = (n: number) => `0192f0c4-7b1e-7000-8000-${String(n).padStart(12, '0')}`
export const ids = { invoice: id(1), confirmation: id(2), other: id(3), answer: id(4) }

/** At 16:12 UTC on 31 December 2026. */
export const healthy: SystemReport = {
  checked_at: '2026-12-31T16:12:00Z',
  queue: { waiting: 4, oldest_seconds: 2, workers: 2 },
  failed: { count: 2, oldest_at: '2026-12-30T19:07:00Z' },
  emails: { today: 37, limit: 100 },
  files: { bytes: 2_254_857_830, count: 6204 },
  services: [
    { key: 'database', state: 'working', last_at: null },
    { key: 'queue', state: 'working', last_at: null },
    { key: 'mail', state: 'working', last_at: '2026-12-31T16:05:00Z' },
    { key: 'exchange_rates', state: 'working', last_at: '2026-12-31T04:00:00Z' },
    { key: 'claude', state: 'working', last_at: '2026-12-31T16:11:00Z' },
    { key: 'pdf', state: 'working', last_at: null },
  ],
  timed: [
    { key: 'account:purge', every: 'day', last_run_at: '2026-12-31T01:30:00Z', last_result: 'ok', next_run_at: '2027-01-01T01:30:00Z' },
    { key: 'admin:close-expired-impersonations', every: 'five_minutes', last_run_at: '2026-12-31T16:10:00Z', last_result: 'ok', next_run_at: '2026-12-31T16:15:00Z' },
    { key: 'analytics:prune', every: 'day', last_run_at: '2026-12-31T02:10:00Z', last_result: 'ok', next_run_at: '2027-01-01T02:10:00Z' },
    { key: 'auth:clear-resets', every: 'day', last_run_at: '2026-12-31T00:10:00Z', last_result: 'ok', next_run_at: '2027-01-01T00:10:00Z' },
    { key: 'fetch_exchange_rates', every: 'day', last_run_at: '2026-12-31T04:00:00Z', last_result: 'ok', next_run_at: '2027-01-01T04:00:00Z' },
    { key: 'model:prune', every: 'day', last_run_at: null, last_result: null, next_run_at: '2027-01-01T00:00:00Z' },
    { key: 'queue:prune-failed', every: 'day', last_run_at: '2026-12-31T00:20:00Z', last_result: 'ok', next_run_at: '2027-01-01T00:20:00Z' },
    { key: 'scheduled:process', every: 'hour', last_run_at: '2026-12-31T16:00:00Z', last_result: 'ok', next_run_at: '2026-12-31T17:00:00Z' },
    { key: 'transactions:check-balances', every: 'day', last_run_at: '2026-12-30T23:30:00Z', last_result: 'failed', next_run_at: '2026-12-31T23:30:00Z' },
  ],
}

/** Half of it did not answer. */
export const broken: SystemReport = {
  ...healthy,
  queue: { waiting: null, oldest_seconds: null, workers: 0 },
  failed: { count: null, oldest_at: null },
  emails: { today: 100, limit: 100 },
  files: { bytes: null, count: null },
  services: [
    { key: 'database', state: 'working', last_at: null },
    { key: 'queue', state: 'down', last_at: null },
    { key: 'mail', state: 'warning', last_at: '2026-12-31T16:05:00Z' },
    { key: 'exchange_rates', state: 'warning', last_at: null },
    { key: 'claude', state: 'off', last_at: '2026-12-31T16:11:00Z' },
    { key: 'pdf', state: 'down', last_at: null },
  ],
  timed: [],
}

export const tasks: FailedTask[] = [
  { id: ids.invoice, key: 'send_invoice_mail', failed_at: '2026-12-31T12:31:00Z', attempts: 5, reason: 'mail', exception: 'TransportException', can_retry: true },
  { id: ids.confirmation, key: 'send_queued_notifications:VerifyEmailNotification', failed_at: '2026-12-30T19:07:00Z', attempts: 5, reason: 'mail', exception: 'TransportException', can_retry: true },
]
/** Of a module that came later. */
export const unknown: FailedTask = { id: ids.other, key: 'deliver_webhook_job', failed_at: '2026-12-30T10:00:00Z', attempts: null, reason: 'other', exception: 'RuntimeException', can_retry: true }
/** The credit for it is back, and the person was told. */
export const answer: FailedTask = { id: ids.answer, key: 'answer_message_job', failed_at: '2026-12-29T10:00:00Z', attempts: 1, reason: 'timeout', exception: 'TimeoutExceededException', can_retry: false }
