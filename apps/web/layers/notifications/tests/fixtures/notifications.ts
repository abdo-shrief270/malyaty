import * as shell from '../../../../tests/fixtures/data'
import * as scheduled from '../../../scheduled/tests/fixtures/scheduled'
import type { AppNotification, NotificationPreferences, PushConfig, PushDevice } from '../../app/types/notifications'

// Sample answers of /packages/contracts/openapi/notifications.yaml, on the day of the other fixtures. tests/contract.test.ts checks them.
const id = (n: number): string => `01jnote${String(n).padStart(19, '0')}`

export const ids = {
  rent: id(1),
  invoice: id(2),
  internet: id(3),
  mona: id(4),
  salary: id(5),
  fridge: id(6),
  gone: id(7),
  budget: id(8),
  computer: id(41),
  phone: id(42),
}

const egp = (amount: number) => ({ amount, currency: 'EGP' })

/** `more` has what differs from an ordinary one that was read. */
export const notification = (own: string, title: string, more: Partial<AppNotification> = {}): AppNotification => ({
  id: own,
  type: 'scheduled.due',
  icon: 'calendar-clock',
  tone: 'neutral',
  title,
  body: null,
  amount: null,
  target: null,
  is_available: true,
  created_at: '2026-12-21T07:00:00Z',
  read_at: '2026-12-21T10:00:00Z',
  ...more,
})

const texts = {
  en: {
    rent: ['Rent is due today', 'Open it when you have paid it'],
    invoice: ['Invoice INV-0011 is late', 'Nile Studio, was due yesterday'],
    internet: ['Internet is due tomorrow', 'It is recorded by itself'],
    mona: ['Mona owes you, due in 1 day', 'Money owed'],
    salary: ['Salary was recorded', 'Into Main bank account'],
    fridge: ['The fridge warranty ends in 14 days', 'Until 1 January'],
    gone: ['This is not available any more', null],
  },
  ar: {
    rent: ['الإيجار مستحق اليوم', 'افتحه عندما تدفعه'],
    invoice: ['الفاتورة INV-0011 متأخرة', 'نايل ستوديو، كانت تستحق أمس'],
    internet: ['الإنترنت مستحق غدًا', 'يُسجَّل تلقائيًا'],
    mona: ['لك عند منى، يستحق بعد يوم', 'لك وعليك'],
    salary: ['سُجّل الراتب', 'في حساب البنك'],
    fridge: ['ضمان الثلاجة ينتهي بعد 14 يومًا', 'حتى 1 يناير'],
    gone: ['لم يعد هذا متاحًا', null],
  },
} as const

/** The newest first. A title comes in the language of the request. */
export const notifications = (language: 'ar' | 'en' = 'en'): AppNotification[] => {
  const say = texts[language]
  const one = (key: keyof typeof say, more: Partial<AppNotification>) => notification(ids[key], say[key][0], { body: say[key][1], ...more })
  return [
    one('rent', { amount: egp(650_000), target: { kind: 'scheduled_item', id: scheduled.ids.rent }, created_at: '2026-12-22T07:00:00Z', read_at: null }),
    one('invoice', { type: 'invoice.late', icon: 'file-text', tone: 'attention', amount: egp(1_200_000), target: { kind: 'invoice', id: id(21) }, created_at: '2026-12-22T07:00:00Z', read_at: null }),
    one('internet', { type: 'scheduled.soon', amount: egp(55_000), target: { kind: 'scheduled_item', id: scheduled.ids.rent } }),
    one('mona', { type: 'due.soon', icon: 'hand-coins', amount: egp(150_000), target: { kind: 'due', id: id(22) } }),
    one('salary', { type: 'scheduled.posted', tone: 'positive', amount: egp(2_500_000), target: { kind: 'transaction', id: id(23) }, created_at: '2026-12-18T07:00:00Z' }),
    one('fridge', { type: 'attachment.expiring', icon: 'paperclip', target: { kind: 'transaction', id: id(24) }, created_at: '2026-12-18T07:00:00Z' }),
    one('gone', { is_available: false, created_at: '2025-12-30T07:00:00Z' }),
  ]
}

/** A limit that is nearly used. Not in the list above. */
export const budgetNotice = (language: 'ar' | 'en' = 'en', month = '2026-12'): AppNotification => {
  const [title, body] = language === 'en' ? ['80% of the limit for Groceries is used', 'Spent in December'] : ['استُخدم 80% من حد البقالة', 'المصروف في ديسمبر']
  return notification(ids.budget, title!, { type: 'budget.threshold', icon: 'gauge', body, amount: egp(480_000), target: { kind: 'budget_month', id: month }, created_at: '2026-12-22T08:00:00Z', read_at: null })
}

const groups = {
  en: [
    ['scheduled_soon', 'Before a bill or rent', '1 day before'],
    ['scheduled_due', 'It is due today', 'Rent, bills, salary'],
    ['scheduled_posted', 'Recorded by itself', 'Only in the app'],
    ['dues', 'Money owed', 'Before the day and when it is late'],
    ['invoices', 'Invoices', 'Late, or paid'],
    ['attachments', 'Warranties and papers', '14 days before they end'],
    ['budgets', 'Budgets', 'When a limit is nearly or all used'],
  ],
  ar: [
    ['scheduled_soon', 'قبل موعد فاتورة أو إيجار', 'قبل يوم واحد'],
    ['scheduled_due', 'عند حلول الموعد', 'إيجار وفواتير وراتب'],
    ['scheduled_posted', 'ما سُجّل تلقائيًا', 'داخل التطبيق فقط'],
    ['dues', 'لك وعليك', 'قبل الموعد وعند التأخر'],
    ['invoices', 'الفواتير', 'عند التأخر أو الدفع'],
    ['attachments', 'الضمانات والأوراق', 'قبل انتهائها بـ14 يومًا'],
    ['budgets', 'الميزانية', 'عند اقتراب الحد أو استخدامه كله'],
  ],
} as const

export const preferences = (language: 'ar' | 'en' = 'en'): NotificationPreferences => ({
  groups: groups[language].map(([key, name, description]) => ({ key, name, description, push: key !== 'scheduled_posted', email: ['scheduled_due', 'invoices'].includes(key) })),
  days_before: 1,
  hours: { from: '09:00', to: '21:00' },
  digests: { weekly: true, monthly: false },
  email: { is_verified: true },
})

/** A real one is as long: an uncompressed point of 65 bytes. */
export const publicKey = `B${'Ab-_'.repeat(21)}Ag`
export const pushConfig: PushConfig = { web: { public_key: publicKey }, fcm: null }
export const nothingSetUp: PushConfig = { web: null, fcm: null }

export const thisComputer: PushDevice = { id: ids.computer, kind: 'web', name: 'Chrome, Windows', is_current: true, is_lasting: true, created_at: '2026-12-20T08:00:00Z', last_used_at: null }
export const phone: PushDevice = { id: ids.phone, kind: 'fcm', name: 'Pixel 9, Android', is_current: false, is_lasting: true, created_at: '2026-12-02T08:00:00Z', last_used_at: '2026-12-22T07:00:00Z' }

export const user = shell.user
