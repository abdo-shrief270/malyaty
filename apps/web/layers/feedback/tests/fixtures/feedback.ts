import type { AdminFeedbackDetail, AdminFeedbackSummary, FeedbackIdea, FeedbackItem } from '#layers/feedback/app/types/feedback'

// Sample answers, checked against /packages/contracts/openapi/feedback.yaml by contract.test.ts.
export const id = (n: number): string => `01jfeedb${String(n).padStart(18, '0')}`
export const ids = { pdf: id(1), budget: id(2), thanks: id(3), bank: id(4), dates: id(5), widget: id(6), omar: id(20), karim: id(21), home: id(30) }

const person = (n: number, name: string, email: string) => ({ id: id(n), name, email })
const message = (values: Partial<AdminFeedbackDetail>): AdminFeedbackDetail => ({
  id: ids.budget,
  kind: 'idea',
  title: 'Share a budget with my wife',
  status: 'new',
  is_public: false,
  votes: 0,
  user: person(21, 'Karim Fathy', 'karim@example.com'),
  answered_at: null,
  answer_emailed: null,
  created_at: '2026-12-31T07:30:00Z',
  body: null,
  workspace: null,
  page: null,
  platform: 'web',
  locale: 'en',
  answer: null,
  admin_note: null,
  ...values,
})

export const messages: AdminFeedbackDetail[] = [
  message({ id: ids.pdf, kind: 'bug', title: 'The invoice PDF does not open on my phone', user: person(20, 'Omar Hassan', 'omar@example.com'), created_at: '2026-12-31T15:02:00Z', page: '/app/invoices/:id', platform: 'ios', body: 'I tap it and see <b>nothing</b>.\nSee https://example.com/screenshot' }),
  message({
    is_public: true,
    votes: 42,
    body: 'We both spend from the same salary. I want one budget that we both see, and to know when one of us goes over it.',
    workspace: { id: ids.home, name: 'البيت' },
    page: '/app/reports',
    platform: 'android',
    locale: 'ar',
    admin_note: 'Fits the shared accounts we already have.',
  }),
  message({ id: ids.thanks, kind: 'other', title: 'Thank you, setting up took one minute', user: person(22, 'منى عادل', 'mona@example.com'), created_at: '2026-12-30T10:00:00Z' }),
  // The person deleted their account and the idea stayed.
  message({ id: ids.bank, title: 'Import from my bank file', status: 'planned', is_public: true, votes: 31, user: null, created_at: '2026-12-27T10:00:00Z' }),
  message({ id: ids.dates, kind: 'bug', title: 'Dates are cut off in Arabic', status: 'done', user: person(23, 'Hany Samir', 'hany@example.com'), created_at: '2026-12-24T10:00:00Z', answer: 'Fixed, thank you for telling us.', answered_at: '2026-12-25T10:00:00Z', answer_emailed: true }),
]

export const summary: AdminFeedbackSummary = { counts: { new: 3, planned: 7, done: 19, declined: 5 }, waiting: 3, newest_new: { id: ids.pdf, title: messages[0]!.title, kind: 'bug' } }

export const ideas: FeedbackIdea[] = [
  { id: ids.budget, kind: 'idea', title: 'Share a budget with my wife', body: messages[1]!.body, status: 'planned', votes: 42, has_voted: true, is_mine: false },
  { id: ids.bank, kind: 'idea', title: 'Import from my bank file', body: null, status: 'planned', votes: 31, has_voted: false, is_mine: false },
  { id: ids.widget, kind: 'idea', title: 'A widget on my home screen', body: null, status: 'new', votes: 12, has_voted: false, is_mine: false },
]

export const mine: FeedbackItem[] = [
  { id: ids.dates, kind: 'bug', title: 'Dates are cut off in Arabic', body: 'In the list of invoices.', status: 'done', is_public: false, votes: 0, answer: 'Fixed, thank you for telling us.\nIt is in the app from today.', answered_at: '2026-12-25T10:00:00Z', created_at: '2026-12-24T10:00:00Z' },
]
