import type { FeedbackKind, FeedbackStatus } from '../types/feedback'

export const FEEDBACK_KINDS: readonly FeedbackKind[] = ['bug', 'idea', 'other']
export const FEEDBACK_STATUSES: readonly FeedbackStatus[] = ['new', 'planned', 'done', 'declined']

/** What the API takes. */
export const FEEDBACK_TITLE = { min: 3, max: 120 }
export const FEEDBACK_TEXT_MAX = 2000

/**
 * A path of the app as the API keeps it (`AppPage`): without the language, the query and everything that is not a plain word,
 * so that the person sees what we see and no id or token leaves the browser.
 */
export function appPageName(path: string): string {
  const parts = barePath(path.replace(/[?#].*$/s, '')).split('/').filter(Boolean)
  return `/${parts.map((part) => (/^[a-z]+([-_][a-z]+)*$/.test(part) && part.length <= 30 ? part : ':id')).join('/')}`
}
