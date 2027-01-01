// packages/contracts/openapi/notifications.yaml

export interface NotificationTarget {
  kind: string
  /** For `budget_month` the month, `2026-12`. */
  id: string
}

export interface AppNotification {
  id: string
  type: string
  icon: string
  tone: 'neutral' | 'positive' | 'attention'
  title: string
  body: string | null
  amount: { amount: number; currency: string } | null
  target: NotificationTarget | null
  is_available: boolean
  created_at: string
  read_at: string | null
}

export interface NotificationsPage {
  data: AppNotification[]
  meta: { next_cursor: string | null; unread: number }
}

export interface PreferenceGroup {
  key: string
  name: string
  description: string
  push: boolean
  email: boolean
}

export type DaysBefore = 1 | 2 | 3 | 7

export interface NotificationPreferences {
  groups: PreferenceGroup[]
  days_before: DaysBefore
  hours: { from: string; to: string }
  digests: { weekly: boolean; monthly: boolean }
  email: { is_verified: boolean }
}

/** What a PUT may hold: only what changes. */
export interface PreferencesChange {
  groups?: { key: string; push?: boolean; email?: boolean }[]
  days_before?: DaysBefore
  digests?: { weekly?: boolean; monthly?: boolean }
}

export interface PushConfig {
  web: { public_key: string } | null
  fcm: { project_id: string; sender_id: string; api_key: string; android_app_id: string | null; ios_app_id: string | null } | null
}

export interface PushDevice {
  id: string
  kind: 'web' | 'fcm'
  name: string
  is_current: boolean
  /** False in a browser where the person did not choose to stay signed in: push ends with the session. */
  is_lasting: boolean
  created_at: string
  last_used_at: string | null
}
