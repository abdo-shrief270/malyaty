import type { Money } from '~/types/api'
import type { ActionCard, AssistantAction, AssistantConversation, AssistantMessage } from '#layers/assistant/app/types/assistant'

export const egp = (amount: number): Money => ({ amount, currency: 'EGP' })
export const id = (n: number): string => `01jcha${String(n).padStart(20, '0')}`
export const ids = { chat: id(1), older: id(2), expense: id(51), change: id(52), removal: id(53), transaction: id(90) }

const card = (values: Partial<ActionCard>): ActionCard => ({ title: 'Expense', icon: 'arrow-up-right', summary: null, amount: null, sign: 0, is_danger: false, note: null, rows: [], link: null, ...values })
export const action = (of: string, values: Partial<ActionCard>, status: AssistantAction['status'] = 'proposed'): AssistantAction => ({ id: of, status, error: null, card: card(values) })

let made = 100
export const message = (values: Partial<AssistantMessage>): AssistantMessage => ({ id: id(++made), role: 'assistant', content: '', figure: null, suggestions: [], status: 'done', error: null, actions: [], created_at: '2026-12-31T12:00:00Z', ...values })
export const said = (content: string): AssistantMessage => message({ role: 'user', content })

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
export const removal = action(ids.removal, { title: 'Remove this expense?', icon: 'x', summary: 'Taxi to the client', amount: egp(12_000), is_danger: true, note: 'It stays in your list, marked as cancelled.', rows: [{ label: 'From', type: 'text', value: 'Cash', was: null }] })

/** What Claude answers in the tests, by a word of the question. */
export const answers: [RegExp, () => AssistantMessage][] = [
  [/food|طعام/, () => message({
    content: '3,240 pounds, which is 410 more than in November. Most of the rise is <b>restaurants</b>.',
    figure: { title: 'Food, December', amount: egp(324_000), rows: [{ label: 'Groceries', detail: '11 purchases', amount: egp(198_000) }, { label: 'Restaurants', detail: null, amount: egp(126_000) }] },
    suggestions: ['Show the restaurants', 'And November?'],
  })],
  [/remove/i, () => message({ content: 'I found one. Removing it puts the money back in Cash.', actions: [removal] })],
  [/600/, () => message({ content: '600 then.', actions: [change] })],
  [/fail/, () => message({ status: 'failed', error: 'unavailable' })],
  [/pause/, () => message({ status: 'failed', error: 'paused' })],
  [/./, () => message({ content: 'Here it is. Shall I save it?', actions: [expense] })],
]

export const older: AssistantConversation = { id: ids.older, title: 'Who owes me money?', last_message_at: '2026-12-20T09:30:00Z', messages: [said('Who owes me money?'), message({ content: 'Delta owes you 9,000.' })] }
