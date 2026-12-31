import type { ActionCard, AssistantAction, AssistantConversation } from '#layers/assistant/app/types/assistant'
import type { AiConsent } from '#layers/ai/app/types/ai'
import * as shell from '../../../../tests/fixtures/data'
import { fail, noContent, ok } from '../../../../tests/support/fake-api'
import { withClaude } from '../../../ai/tests/support/claude-api'
import { everyKey, TransactionsApi } from '../../../transactions/tests/support/transactions-api'
import * as data from '../fixtures/assistant'

/** The routes of /packages/contracts/openapi/assistant.yaml. An answer is there the second time somebody asks for it. */
export class AssistantApi extends TransactionsApi {
  chats: AssistantConversation[] = [data.older]
  private made = 10

  constructor(consent: Partial<AiConsent> = { has_agreed: true, agreed_at: '2026-12-31T12:00:00Z' }) {
    super([...everyKey, 'assistant.view'])
    withClaude(this, consent)
    for (const workspace of [shell.ids.personal, shell.ids.shop]) {
      const before = this.capabilities[workspace]!
      this.capabilities[workspace] = { ...before, nav: [{ key: 'assistant', route: '/app/assistant', icon: 'message-circle' }, ...before.nav], widgets: [{ key: 'ask_assistant', size: 'full' }, ...before.widgets] }
    }

    const find = (id?: string) => this.chats.find((chat) => chat.id === id)
    const write = (chat: AssistantConversation, text: string) => {
      const next = { ...chat, messages: [...chat.messages, data.said(text), data.message({ status: 'thinking' })] }
      this.chats = [next, ...this.chats.filter((other) => other.id !== chat.id)]
      return next
    }
    this.on('GET', '/assistant/conversations', () => ok({ data: this.chats.map(({ messages: _messages, ...chat }) => chat), meta: { next_cursor: null } }))
    this.on('POST', '/assistant/conversations', ({ body }) => ({ status: 201, body: { data: write({ id: data.id(++this.made), title: String(body?.text), last_message_at: '2026-12-31T12:00:00Z', messages: [] }, String(body?.text)) } }))
    this.on('POST', '/assistant/conversations/*/messages', ({ body }, [id]) => {
      const chat = find(id)
      return chat ? ok({ data: write(chat, String(body?.text)) }) : fail(404, 'not_found')
    })
    this.on('GET', '/assistant/conversations/*', (_request, [id]) => {
      const chat = find(id)
      if (!chat) return fail(404, 'not_found')
      const last = chat.messages.at(-1)
      if (last?.status === 'thinking') {
        const asked = chat.messages.at(-2)!.content
        const answer = data.answers.find(([words]) => words.test(asked))![1]()
        const done = { ...chat, messages: [...chat.messages.slice(0, -1), { ...answer, id: last.id }] }
        this.chats = this.chats.map((other) => (other.id === id ? done : other))
        return ok({ data: done })
      }
      return ok({ data: chat })
    })
    this.on('DELETE', '/assistant/conversations/*', (_request, [id]) => {
      this.chats = this.chats.filter((chat) => chat.id !== id)
      return noContent()
    })
    this.on('POST', '/assistant/actions/*/confirm', (_request, [id]) => ok({ data: this.decide(id!, 'done', { link: { type: 'transaction', id: data.ids.transaction } }) }))
    this.on('POST', '/assistant/actions/*/dismiss', (_request, [id]) => ok({ data: this.decide(id!, 'dismissed') }))
  }

  /** Changes a card in whatever chat it is. */
  decide(id: string, status: AssistantAction['status'], card: Partial<ActionCard> = {}, error: string | null = null): AssistantAction | undefined {
    let changed: AssistantAction | undefined
    this.chats = this.chats.map((chat) => ({
      ...chat,
      messages: chat.messages.map((message) => ({
        ...message,
        actions: message.actions.map((action) => (action.id === id ? (changed = { ...action, status, error, card: { ...action.card, ...card } }) : action)),
      })),
    }))
    return changed
  }
}
