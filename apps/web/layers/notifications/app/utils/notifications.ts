import type { AppNotification, NotificationPreferences, NotificationTarget, PreferencesChange } from '../types/notifications'

const PAGES: Record<string, string> = {
  scheduled_item: '/app/scheduled',
  due: '/app/dues',
  invoice: '/app/invoices',
  transaction: '/app/transactions',
  account: '/app/accounts',
  contact: '/app/contacts',
  project: '/app/projects',
}

/** The page of what a notification is about, without the language prefix. Null for a kind this app does not know (yet). */
export function targetPath(target: NotificationTarget | null | undefined): string | null {
  // The plan of a month, which shows what was planned then: limits, envelopes or parts, and the limits of projects.
  if (target?.kind === 'budget_month') return /^\d{4}-(0[1-9]|1[0-2])$/.test(target.id) ? `/app/budgets?month=${target.id}` : null
  if (!target || !Object.hasOwn(PAGES, target.kind) || !/^[0-9a-z]{26}$/i.test(target.id)) return null
  return `${PAGES[target.kind]}/${target.id}`
}

const dayBefore = (day: string): string => new Date(Date.parse(`${day}T00:00:00Z`) - 86_400_000).toISOString().slice(0, 10)

/** Which days are today and yesterday in the workspace, and what a moment is called there. */
export function noticeDays(timeZone: string | undefined, locale: string, now = new Date()) {
  const today = todayIn(timeZone, now)
  const yesterday = dayBefore(today)
  const show = (at: Date, options: Intl.DateTimeFormatOptions) => {
    const format = (zone?: string) => new Intl.DateTimeFormat(intlLocale(locale), { ...options, numberingSystem: 'latn', calendar: 'gregory', timeZone: zone }).format(at)
    try {
      return format(timeZone)
    } catch {
      // A timezone this browser does not know; todayIn() does the same.
      return format()
    }
  }
  const dayOf = (iso: string): string => todayIn(timeZone, new Date(iso))
  return {
    isToday: (iso: string): boolean => dayOf(iso) >= today,
    /** The time today, `yesterday`, or the day. */
    label: (iso: string, yesterdayWord: string): string => {
      const day = dayOf(iso)
      if (day >= today) return show(new Date(iso), { timeStyle: 'short' })
      if (day === yesterday) return yesterdayWord
      const year = day.slice(0, 4) === today.slice(0, 4) ? undefined : 'numeric'
      return show(new Date(iso), { day: 'numeric', month: locale.startsWith('ar') ? 'long' : 'short', year })
    },
  }
}

/** `21:00` as what a clock says and the part of the day: `{ time: '9:00', part: 'evening' }`. */
export function hourOfDay(time: string): { time: string; part: 'morning' | 'afternoon' | 'evening' } {
  const [hour = 0, minute = 0] = time.split(':').map(Number)
  const part = hour % 24 < 12 ? 'morning' : hour < 17 ? 'afternoon' : 'evening'
  return { time: `${hour % 12 || 12}:${String(minute).padStart(2, '0')}`, part }
}

export function withChange(before: NotificationPreferences, change: PreferencesChange): NotificationPreferences {
  return {
    ...before,
    groups: before.groups.map((group) => ({ ...group, ...change.groups?.find(({ key }) => key === group.key) })),
    days_before: change.days_before ?? before.days_before,
    digests: { ...before.digests, ...change.digests },
  }
}

export const isUnread = (notification: AppNotification): boolean => notification.read_at === null

/** The key of a push subscription as the API writes it (base64url). */
export function keyText(key: ArrayBuffer | null | undefined): string {
  return key ? btoa(String.fromCharCode(...new Uint8Array(key))).replaceAll('+', '-').replaceAll('/', '_').replace(/=+$/, '') : ''
}
