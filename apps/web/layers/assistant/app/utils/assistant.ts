import type { ActionCard, LinkType } from '../types/assistant'

const places: Record<LinkType, (id: string, card: ActionCard) => string> = {
  transaction: (id) => `/app/transactions/${id}`,
  account: (id) => `/app/accounts/${id}`,
  category: () => '/app/settings/categories',
  contact: (id) => `/app/contacts/${id}`,
  due: (id) => `/app/dues/${id}`,
  scheduled: (id) => `/app/scheduled/${id}`,
  project: (id) => `/app/projects/${id}`,
  invoice: (id) => `/app/invoices/${id}`,
  // Hours have no page of their own: the week they are in.
  time_entry: (_id, card) => {
    const day = card.rows.find((row) => row.type === 'date')?.value
    return typeof day === 'string' ? `/app/time?week=${day}` : '/app/time'
  },
  // A budget has no page of its own: the month shows all of them.
  budget: () => '/app/budgets',
  goal: (id) => `/app/goals/${id}`,
  loan: (id) => `/app/people/loans/${id}`,
  shared_expense: (id) => `/app/shared-expenses/${id}`,
  // By the id of its account.
  card: (id) => `/app/cards/${id}`,
  // The page of what is ahead holds all of them, and there is one zakat.
  scenario: () => '/app/ahead',
  holding: (id) => `/app/worth/${id}`,
  zakat: () => '/app/zakat',
  cost_center: (id) => `/app/assets/${id}`,
}
/** Where the thing a card made or changed is, as a path without the language prefix. Null for a kind this app does not know yet. */
export const placeOf = (card: ActionCard): string | null => (card.link ? (places[card.link.type]?.(card.link.id, card) ?? null) : null)

/** The words for why an answer did not come. A reason this app does not know yet is an ordinary failure. */
export const failedKey = (error: string | null): string => `assistant.failed.${error === 'refused' || error === 'too_long' || error === 'paused' ? error : 'unavailable'}`

/** How long to wait before asking again whether Claude is done: answers take some seconds, a few take a minute. */
export const waitBeforeAsking = (asked: number): number => (asked < 15 ? 1000 : 2500)
/** The API gives up after a minute and a half. */
export const MOST_QUESTIONS = 60

/** What somebody can say is the matter with an answer. */
export const ANSWER_REASONS = ['offensive', 'wrong', 'other'] as const
