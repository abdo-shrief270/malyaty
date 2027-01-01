// The shapes of packages/contracts/openapi/operations.yaml. A part that did not answer is null.

export type ServiceKey = 'database' | 'queue' | 'mail' | 'exchange_rates' | 'claude' | 'pdf'
export type ServiceState = 'working' | 'warning' | 'down' | 'off'

export interface SystemService {
  key: ServiceKey
  state: ServiceState
  last_at: string | null
}

export interface TimedTask {
  /** The name of a command or a job. A later module can bring one that is not known here. */
  key: string
  /** `five_minutes`, `hour`, `day` or a cron expression. */
  every: string
  last_run_at: string | null
  last_result: 'ok' | 'failed' | null
  next_run_at: string
}

export interface SystemReport {
  checked_at: string
  queue: { waiting: number | null; oldest_seconds: number | null; workers: number }
  failed: { count: number | null; oldest_at: string | null }
  emails: { today: number | null; limit: number | null }
  files: { bytes: number | null; count: number | null }
  services: SystemService[]
  timed: TimedTask[]
}

export interface FailedTask {
  id: string
  key: string
  failed_at: string
  attempts: number | null
  reason: 'timeout' | 'mail' | 'network' | 'too_many_attempts' | 'other'
  /** The name of a class, without its message. */
  exception: string | null
  /** False when running it again would do nothing by now, or harm. Such a task can only be removed. */
  can_retry: boolean
}

export interface FailedTasksPage {
  data: FailedTask[]
  meta: { next_cursor: string | null; total: number }
}
