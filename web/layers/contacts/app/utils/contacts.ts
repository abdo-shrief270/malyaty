import type { Money, Persona } from '~/types/api'
import type { Contact, ContactInput, ContactRole, ContactSummary, Due, DueDirection, DueKind, DuePayment, DueStatus } from '../types/contacts'

export const contactRoles = ['client', 'vendor', 'employee', 'person'] as const satisfies readonly ContactRole[]
export const dueKinds = ['loan', 'shared_expense', 'milestone', 'invoice', 'vendor_bill', 'expense_claim', 'other'] as const satisfies readonly DueKind[]

export const rolesOf = (contact: Pick<ContactInput, `is_${ContactRole}`>): ContactRole[] => contactRoles.filter((role) => contact[`is_${role}`])

/** What the list of contacts shows. Kept while somebody looks at one of them, and never in the address: it can be a name. */
export interface ContactFilter {
  search: string
  role: '' | ContactRole
  archived: boolean
}
export const noContactFilter = (): ContactFilter => ({ search: '', role: '', archived: false })

/** The same for what is owed. `owed` is everything open, in part or in full; '' is all of it. */
export interface DueFilter {
  direction: DueDirection
  status: '' | 'owed' | Extract<DueStatus, 'settled' | 'cancelled'>
  late: boolean
  kind: '' | DueKind
  contact: ContactSummary | null
  from: string
  to: string
}
export const noDueFilter = (): DueFilter => ({ direction: 'receivable', status: 'owed', late: false, kind: '', contact: null, from: '', to: '' })

/**
 * What calls the first number of a phone field: people write "0100 123 4567 / 02 1234567" and "2700 x12" in it. Null
 * when nothing in it can be dialled.
 */
export function phoneHref(phone: string): string | null {
  const [first = ''] = phone.split(/[/;,x]/i)
  const digits = first.replace(/[^\d+*#]/g, '')
  return /\d{3}/.test(digits) ? `tel:${digits.replaceAll('#', '%23')}` : null
}

export const emailHref = (email: string): string => `mailto:${email.split('@').map(encodeURIComponent).join('@')}`

/** The days the API takes for a due. */
export const FIRST_DUE_DAY = '1900-01-01'
export const LAST_DUE_DAY = '2200-12-31'
export const isDueDay = (day: string): boolean => /^\d{4}-\d{2}-\d{2}$/.test(day) && day >= FIRST_DUE_DAY && day <= LAST_DUE_DAY

/** What can still be paid of a due: what waits is taken already. */
export const leftOf = ({ remaining, waiting }: Pick<Due, 'remaining' | 'waiting'>): Money => ({ ...remaining, amount: Math.max(0, remaining.amount - waiting.amount) })
/** What is owed, and how much of that waits to be counted. */
export type Owed = Pick<Due, 'remaining' | 'waiting'>
/** The same once `amount` more is paid. A payment that does not count yet, as one of a day to come, only waits: all of it stays owed. */
export const owedAfter = ({ remaining, waiting }: Owed, amount: number, counts: boolean): Owed =>
  counts ? { remaining: { ...remaining, amount: remaining.amount - amount }, waiting } : { remaining, waiting: { ...waiting, amount: waiting.amount + amount } }
/** What cannot be taken back by lowering the amount: paid, or waiting to be. */
export const takenOf = ({ settled, waiting }: Pick<Due, 'settled' | 'waiting'>): Money => ({ ...settled, amount: settled.amount + waiting.amount })
export const isWaiting = ({ status }: Pick<DuePayment, 'status'>): boolean => status === 'draft' || status === 'pending'

/** Whether what is on screen may be out of date after this failure: changed after all, or changed by somebody else. */
export function isBehind(cause: unknown): boolean {
  return isAnswerLost(cause) || (isApiError(cause) && [403, 404, 409].includes(cause.status))
}

/** The record is gone, or the person may not see it any more. */
export const isGone = (cause: unknown): boolean => isApiError(cause) && cause.status === 404

const same = (a: unknown, b: unknown): boolean => JSON.stringify(a) === JSON.stringify(b)

/** The fields of a form that differ from what is saved. */
export const changedFields = <T extends object>(draft: T, saved: T): Partial<T> =>
  Object.fromEntries(Object.entries(draft).filter(([name, value]) => !same(value, saved[name as keyof T]))) as Partial<T>

/**
 * A newer version of the record arrived under a form somebody is typing in: what they did not touch follows it, so that
 * saving does not put back what somebody else changed.
 */
export function followRecord<T extends object>(draft: T, before: T, now: T): void {
  for (const name of Object.keys(now) as (keyof T)[]) {
    if (same(draft[name], before[name])) draft[name] = now[name]
  }
}

/** The fields of a contact as a form holds them: '' stands for nothing. */
export function contactFields(contact: Contact | null) {
  return {
    name: contact?.name ?? '',
    phone: contact?.phone ?? '',
    email: contact?.email ?? '',
    notes: contact?.notes ?? '',
    is_client: contact?.is_client ?? false,
    is_vendor: contact?.is_vendor ?? false,
    is_employee: contact?.is_employee ?? false,
    is_person: contact?.is_person ?? false,
    linked_user_id: contact?.linked_user_id ?? '',
  }
}

/**
 * What a new contact most likely is, ticked for them in its form: somebody they know in a personal workspace, a client
 * when money comes in for a freelancer. Nothing where it could be either.
 */
export function usualRole(persona: Persona | undefined, flow?: 'in' | 'out'): ContactRole | undefined {
  if (persona === 'essentials') return 'person'
  return persona === 'freelancer' && flow === 'in' ? 'client' : undefined
}
