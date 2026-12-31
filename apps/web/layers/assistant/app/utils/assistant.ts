import type { ActionCard, LinkType } from '../types/assistant'

/** Where the thing a card made or changed is, as a path without the language prefix. */
const places: Record<LinkType, (id: string) => string> = {
  transaction: (id) => `/app/transactions/${id}`,
  account: (id) => `/app/accounts/${id}`,
  category: () => '/app/settings/categories',
  contact: (id) => `/app/contacts/${id}`,
  due: (id) => `/app/dues/${id}`,
  scheduled: (id) => `/app/scheduled/${id}`,
}
export const placeOf = (link: ActionCard['link']): string | null => (link ? (places[link.type]?.(link.id) ?? null) : null)

/** How long to wait before asking again whether Claude is done: answers take some seconds, a few take a minute. */
export const waitBeforeAsking = (asked: number): number => (asked < 15 ? 1000 : 2500)
/** The API gives up after a minute and a half. */
export const MOST_QUESTIONS = 60
