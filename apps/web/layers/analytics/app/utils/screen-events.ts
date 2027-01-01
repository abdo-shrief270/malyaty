import type { ScreenEvent } from '../types/analytics'

/** What the contract allows: a batch of 50, and one a minute. */
const BATCH = 50
const EVERY = 60_000
/** Long enough that a page has loaded before anything is sent. */
const FIRST = 10_000

export interface OpenedScreen {
  userId: string
  workspaceId: string
  module: string
}

/**
 * Gathers which feature modules somebody opened a screen of and sends it now and then. The same module in the same workspace
 * is told once a day: what was told is remembered in this browser, a day at a time. Counting never gets in the way: nothing
 * waits for it, and what could not be sent is forgotten.
 */
export function createScreenEvents(send: (events: ScreenEvent[], leaving: boolean) => Promise<unknown>) {
  let queue: ScreenEvent[] = []
  let timer: ReturnType<typeof setTimeout> | undefined
  let sentAt = -Infinity
  let told: { key: string; day: string; seen: Set<string> } | null = null

  function toldToday(userId: string): Set<string> {
    const [key, day] = [`opened-screens:${userId}`, platformDay()]
    if (told?.key === key && told.day === day) return told.seen
    let seen: unknown = null
    try {
      const kept = JSON.parse(window.localStorage.getItem(key) ?? 'null') as { day?: unknown; seen?: unknown } | null
      if (kept?.day === day) seen = kept.seen
    } catch {
      // Storage is blocked or holds something else: this visit remembers by itself.
    }
    told = { key, day, seen: new Set(Array.isArray(seen) ? seen.map(String) : []) }
    return told.seen
  }

  function remember(): void {
    try {
      if (told) window.localStorage.setItem(told.key, JSON.stringify({ day: told.day, seen: [...told.seen] }))
    } catch {
      // As above.
    }
  }

  function opened({ userId, workspaceId, module }: OpenedScreen): void {
    const seen = toldToday(userId)
    const what = `${workspaceId}:${module}`
    if (seen.has(what)) return
    seen.add(what)
    remember()
    queue.push({ name: 'screen.opened', module, workspace_id: workspaceId, occurred_at: new Date().toISOString() })
    plan()
  }

  function plan(): void {
    timer ??= setTimeout(whenIdle, Math.max(FIRST, sentAt + EVERY - Date.now()))
  }

  function whenIdle(): void {
    if ('requestIdleCallback' in window) window.requestIdleCallback(() => flush(), { timeout: 5_000 })
    else flush()
  }

  /** `leaving`: the page may be gone in a moment, so this is the last chance. */
  function flush(leaving = false): void {
    clearTimeout(timer)
    timer = undefined
    const batch = queue.splice(0, BATCH)
    if (!batch.length) return
    sentAt = Date.now()
    void send(batch, leaving).catch(() => undefined)
    if (queue.length) plan()
  }

  /** Somebody else is signed in: what the one before opened is not theirs to send. */
  function forget(): void {
    queue = []
    told = null
    clearTimeout(timer)
    timer = undefined
  }

  return { opened, flush, forget }
}
