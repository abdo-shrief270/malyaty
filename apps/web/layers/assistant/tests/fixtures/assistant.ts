import type { Money } from '~/types/api'
import type { ActionCard, AssistantAction, AssistantConversation, AssistantInsight, AssistantMessage } from '#layers/assistant/app/types/assistant'

export const egp = (amount: number): Money => ({ amount, currency: 'EGP' })
export const id = (n: number): string => `01jcha${String(n).padStart(20, '0')}`
export const ids = { chat: id(1), older: id(2), expense: id(51), change: id(52), removal: id(53), email: id(54), transaction: id(90) }

const card = (values: Partial<ActionCard>): ActionCard => ({ title: 'Expense', icon: 'arrow-up-right', summary: null, amount: null, sign: 0, is_danger: false, button: 'Save', done: 'Saved', note: null, rows: [], link: null, ...values })
export const action = (of: string, values: Partial<ActionCard>, status: AssistantAction['status'] = 'proposed'): AssistantAction => ({ id: of, status, revision: 1, error: null, card: card(values) })

let made = 100
export const message = (values: Partial<AssistantMessage>): AssistantMessage => ({ id: id(++made), role: 'assistant', content: '', has_photo: false, figure: null, suggestions: [], status: 'done', error: null, actions: [], created_at: '2026-12-31T12:00:00Z', ...values })
export const said = (content: string, has_photo = false): AssistantMessage => message({ role: 'user', content, has_photo })

export const expense = action(ids.expense, {
  summary: 'Internet',
  amount: egp(50_000),
  rows: [
    { label: 'From', type: 'text', value: 'Cash', was: null },
    { label: 'Category', type: 'text', value: 'Internet', was: null },
    { label: 'Date', type: 'date', value: '2026-12-31', was: null },
  ],
})
export const change = action(ids.change, {
  title: 'Change this expense',
  icon: 'pencil',
  summary: 'Internet',
  rows: [
    { label: 'Amount', type: 'money', value: egp(60_000), was: egp(50_000) },
    { label: 'Tag', type: 'text', value: null, was: 'Home' },
    { label: 'Switched on', type: 'feature', value: 'multi_currency', was: null },
  ],
})
export const removal = action(ids.removal, { title: 'Remove this expense?', icon: 'x', summary: 'Taxi to the client', amount: egp(12_000), is_danger: true, button: 'Remove', done: 'Removed', note: 'It stays in your list, marked as cancelled.', rows: [{ label: 'From', type: 'text', value: 'Cash', was: null }] })

export const email = action(ids.email, { title: 'Send this invoice', icon: 'send', summary: 'INV-7', amount: egp(900_000), button: 'Send', done: 'Sent', rows: [{ label: 'To', type: 'text', value: 'mona@example.com', was: null }] })

/** From a photo. */
export const receipt = action(ids.expense, { ...expense.card, summary: 'Supermarket', amount: egp(32_450), rows: [...expense.card.rows, { label: 'Photo', type: 'text', value: 'Attached', was: null }] })

export const noInsight: AssistantInsight = { month: '2026-12', status: 'none', error: null, headline: null, points: [], written_at: null }
export const insight: AssistantInsight = {
  month: '2026-12',
  status: 'done',
  error: null,
  headline: 'December is calmer than November, <b>so far</b>.',
  points: [
    { tone: 'good', title: 'More came in', text: 'Two clients paid this month.', amount: egp(4_200_000) },
    { tone: 'watch', title: 'Restaurants are up', text: 'Most of it is from the last two weeks.', amount: egp(126_000) },
    { tone: 'plain', title: 'Rent as always', text: 'It is the largest part again.', amount: null },
  ],
  written_at: '2026-12-31T12:00:00Z',
}

/** What Claude answers in the tests, by a word of the question. */
export const answers: [RegExp, () => AssistantMessage][] = [
  [/food|طعام/, () => message({
    content: '3,240 pounds, which is 410 more than in November. Most of the rise is <b>restaurants</b>.',
    figure: { title: 'Food, December', amount: egp(324_000), rows: [{ label: 'Groceries', detail: '11 purchases', amount: egp(198_000) }, { label: 'Restaurants', detail: null, amount: egp(126_000) }] },
    suggestions: ['Show the restaurants', 'And November?'],
  })],
  [/remove/i, () => message({ content: 'I found one. Removing it puts the money back in Cash.', actions: [removal] })],
  [/email/, () => message({ content: 'It goes to Mona.', actions: [email], suggestions: ['Who has not paid?'] })],
  [/600/, () => message({ content: '600 then.', actions: [change] })],
  [/fail/, () => message({ status: 'failed', error: 'unavailable' })],
  [/pause/, () => message({ status: 'failed', error: 'paused' })],
  [/^$|photo/, () => message({ content: 'I read the receipt. Shall I save it?', actions: [receipt] })],
  [/./, () => message({ content: 'Here it is. Shall I save it?', actions: [expense] })],
]

export const older: AssistantConversation = { id: ids.older, title: 'Who owes me money?', last_message_at: '2026-12-20T09:30:00Z', messages: [said('Who owes me money?'), message({ content: 'Delta owes you 9,000.' })] }
