import type { Money } from '~/types/api'
import type { CategoryKind, TagSummary } from '#layers/categories/app/types/categories'
import type { ContactSummary } from '#layers/contacts/app/types/contacts'
import type { EntryInput, EntryLineInput, TemplatePayload, Transaction, TransactionType } from '../types/transactions'
import { transferSides } from './transactions'

/** One part of the amount. With only one, it has the whole amount and `amount` says nothing. */
export interface DraftLine {
  key: string
  /** Of a line that is saved already. */
  id: string | null
  category: string | null
  amount: number | null
  /** What is typed for the amount is none. */
  invalid: boolean
  note: string
}

/** What somebody fills in about an expense, an income or a transfer, or about the template of one. */
export interface EntryDraft {
  type: TransactionType
  /** The account, or the one the money leaves. */
  account: string | null
  to: string | null
  amount: number | null
  amountInvalid: boolean
  received: number | null
  receivedInvalid: boolean
  lines: DraftLine[]
  description: string
  contact: ContactSummary | null
  tags: TagSummary[]
}

let added = 0
export const newLine = (line: Partial<DraftLine> = {}): DraftLine => ({ key: line.id ?? `new-${++added}`, id: null, category: null, amount: null, invalid: false, note: '', ...line })

export const emptyDraft = (type: TransactionType): EntryDraft => ({
  type,
  account: null,
  to: null,
  amount: null,
  amountInvalid: false,
  received: null,
  receivedInvalid: false,
  lines: [newLine()],
  description: '',
  contact: null,
  tags: [],
})

export function draftOf(transaction: Transaction): EntryDraft {
  const { from, to } = transferSides(transaction)
  const isTransfer = transaction.type === 'transfer'
  const isSplit = transaction.lines.length > 1
  return {
    ...emptyDraft(transaction.type),
    account: (isTransfer ? from.account : transaction.account)?.id ?? null,
    to: isTransfer ? (to.account?.id ?? null) : null,
    amount: (isTransfer ? from.amount : transaction.amount)?.amount ?? null,
    received: isTransfer ? (to.amount?.amount ?? null) : null,
    lines: transaction.lines.map((line) => newLine({ id: line.id, category: line.category?.id ?? null, amount: isSplit ? line.amount.amount : null, note: line.note ?? '' })),
    description: transaction.description ?? '',
    contact: transaction.contact && { id: transaction.contact.id, name: transaction.contact.name },
    tags: transaction.tags.map(({ id, name }) => ({ id, name })),
  }
}

/** A template carries ids only: its contact and tags are given with their names, without the ones that are gone. */
export function draftOfTemplate(payload: TemplatePayload, contact: ContactSummary | null, tags: TagSummary[]): EntryDraft {
  const isSplit = (payload.lines?.length ?? 0) > 1
  return {
    ...emptyDraft(payload.type),
    account: payload.account_id ?? payload.from_account_id ?? null,
    to: payload.to_account_id ?? null,
    amount: payload.amount?.amount ?? null,
    received: payload.received?.amount ?? null,
    lines: payload.lines?.length ? payload.lines.map((line) => newLine({ category: line.category_id ?? null, amount: isSplit ? (line.amount?.amount ?? null) : null, note: line.note ?? '' })) : [newLine()],
    description: payload.description ?? '',
    contact,
    tags,
  }
}

const ofLine = (line: DraftLine): EntryLineInput => ({ ...(line.id ? { id: line.id } : {}), category_id: line.category, note: line.note.trim() || null })

/** The fields of a request, each said out loud: one that is empty is null. `currency` and `arrives` are those of the accounts. */
export function entryInput(draft: EntryDraft, currency: string, arrives: string | null): EntryInput {
  const money = (amount: number | null, code: string): Money | undefined => (amount === null ? undefined : { amount, currency: code })
  const amount = money(draft.amount, currency)
  const common = { ...(amount ? { amount } : {}), description: draft.description.trim() || null, contact_id: draft.contact?.id ?? null, tag_ids: draft.tags.map((tag) => tag.id) }
  if (draft.type === 'transfer') {
    const received = arrives && arrives !== currency ? money(draft.received, arrives) : undefined
    return { ...(draft.account ? { from_account_id: draft.account } : {}), ...(draft.to ? { to_account_id: draft.to } : {}), ...(received ? { received } : {}), ...common }
  }
  const isSplit = draft.lines.length > 1
  const lines = draft.lines.map((line) => {
    const part = isSplit ? money(line.amount, currency) : undefined
    return { ...ofLine(line), ...(part ? { amount: part } : {}) }
  })
  return { type: draft.type, ...(draft.account ? { account_id: draft.account } : {}), ...common, lines }
}

/** The same without what is empty, which a template leaves open. */
export function templatePayload(draft: EntryDraft, currency: string, arrives: string | null): TemplatePayload {
  const { lines, tag_ids: tags, ...rest } = entryInput(draft, currency, arrives)
  const filled = <T extends object>(fields: T): Partial<T> => Object.fromEntries(Object.entries(fields).filter(([, value]) => value !== null)) as Partial<T>
  const parts = (lines ?? []).map(filled)
  return { ...filled(rest), type: draft.type, ...(tags?.length ? { tag_ids: tags } : {}), ...(parts.some((part) => Object.keys(part).length) ? { lines: parts } : {}) }
}

/**
 * What is left of the amount when the parts are taken off; below zero when they are too much. Null while there is no
 * amount. The parts together can be more than a number holds exactly, so they are added up as bigints.
 */
export function leftToSplit(total: number | null, lines: Pick<DraftLine, 'amount'>[]): bigint | null {
  return total === null ? null : lines.reduce((left, line) => left - BigInt(line.amount ?? 0), BigInt(total))
}

/** Categories are of one kind: an expense's say nothing about an income. */
export const kindOf = (type: TransactionType): CategoryKind | null => (type === 'transfer' ? null : type)


/** What a line says, without the key its row has on screen. */
const said = (value: unknown): string => JSON.stringify(value, (name, inner: unknown) => (name === 'key' ? undefined : inner))
export const copyDraft = <T>(value: T): T => JSON.parse(JSON.stringify(value)) as T
export const sameDraft = (a: unknown, b: unknown): boolean => said(a) === said(b)

/** What of a change goes to the API: money and accounts of a transfer together, since each says something about the others. */
export function entryChanges(now: EntryInput, saved: EntryInput): Partial<EntryInput> {
  const changed = changedFields(now, saved)
  const sides = ['from_account_id', 'to_account_id', 'amount', 'received'] as const
  if (sides.some((name) => name in changed)) for (const name of sides) if (now[name]) Object.assign(changed, { [name]: now[name] })
  return changed
}

/** The currencies of the accounts a template names, as far as its amounts say. */
export function currenciesOf(payload: TemplatePayload | undefined): Record<string, string> {
  const found: Record<string, string> = {}
  const [from, to] = [payload?.account_id ?? payload?.from_account_id, payload?.to_account_id]
  if (from && payload?.amount) found[from] = payload.amount.currency
  if (to && payload?.amount) found[to] = (payload.received ?? payload.amount).currency
  return found
}
