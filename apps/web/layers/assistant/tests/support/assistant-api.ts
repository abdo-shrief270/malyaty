import type { ActionCard, AssistantAction, AssistantConversation, AssistantInsight } from '#layers/assistant/app/types/assistant'
import type { AiConsent } from '#layers/ai/app/types/ai'
import * as shell from '../../../../tests/fixtures/data'
import { fail, noContent, ok } from '../../../../tests/support/fake-api'
import { withClaude } from '../../../ai/tests/support/claude-api'
import { everyKey, TransactionsApi } from '../../../transactions/tests/support/transactions-api'
import * as data from '../fixtures/assistant'

/** The routes of /packages/contracts/openapi/assistant.yaml. An answer is there the second time somebody asks for it. */
export class AssistantApi extends TransactionsApi {
  chats: AssistantConversation[] = [data.older]
  insight: AssistantInsight = data.noInsight
  private made = 10

  constructor(consent: Partial<AiConsent> = { has_agreed: true, agreed_at: '2026-12-31T12:00:00Z' }) {
    super([...everyKey, 'assistant.view'])
    withClaude(this, consent)
    for (const workspace of [shell.ids.personal, shell.ids.shop]) {
      const before = this.capabilities[workspace]!
      this.capabilities[workspace] = { ...before, nav: [{ key: 'assistant', route: '/app/assistant', icon: 'message-circle' }, ...before.nav], widgets: [{ key: 'ask_assistant', size: 'full' }, { key: 'month_insight', size: 'full' }, ...before.widgets] }
    }

    const find = (id?: string) => this.chats.find((chat) => chat.id === id)
    const write = (chat: AssistantConversation, body: Record<string, unknown> | null) => {
      const next = { ...chat, messages: [...chat.messages, data.said(String(body?.text ?? ''), !!body?.photo), data.message({ status: 'thinking' })] }
      this.chats = [next, ...this.chats.filter((other) => other.id !== chat.id)]
      return next
    }
    this.on('GET', '/assistant/conversations', () => ok({ data: this.chats.map(({ messages: _messages, ...chat }) => chat), meta: { next_cursor: null } }))
    this.on('POST', '/assistant/conversations', ({ body }) => ({ status: 201, body: { data: write({ id: data.id(++this.made), title: String(body?.text ?? 'Photo'), last_message_at: '2026-12-31T12:00:00Z', messages: [] }, body) } }))
    this.on('POST', '/assistant/conversations/*/messages', ({ body }, [id]) => {
      const chat = find(id)
      return chat ? ok({ data: write(chat, body) }) : fail(404, 'not_found')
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
    this.on('POST', '/assistant/reports', () => noContent())
    // A browser test puts a real picture in front of this one.
    this.on('GET', '/assistant/messages/*/photo', () => ok('a picture'))
    this.on('GET', '/assistant/insights', () => {
      const now = this.insight
      if (now.status === 'thinking') this.insight = data.insight
      return ok({ data: now })
    })
    this.on('POST', '/assistant/insights', ({ body }) => ok({ data: (this.insight = { ...data.noInsight, month: String(body?.month), status: 'thinking' }) }))
    this.on('POST', '/assistant/actions/*/confirm', ({ body }, [id]) => {
      const shown = this.chats.flatMap((chat) => chat.messages.flatMap((message) => message.actions)).find((action) => action.id === id)
      if (body?.revision !== shown?.revision) return fail(409, 'assistant_action_changed')
      return ok({ data: this.decide(id!, 'done', { link: { type: 'transaction', id: data.ids.transaction } }) })
    })
    this.on('POST', '/assistant/actions/*/dismiss', (_request, [id]) => ok({ data: this.decide(id!, 'dismissed') }))
  }

  /** A form is noted as what its fields hold; of the photo, that there is one. */
  override handle(method: string, url: string, headers: Record<string, string>, rawBody: string | FormData | null) {
    let body = rawBody
    if (body instanceof FormData) body = JSON.stringify(Object.fromEntries([...body].map(([name, value]) => [name, typeof value === 'string' ? value : { type: value.type, size: value.size }])))
    else if (body?.startsWith('--')) {
      const text = /name="text"\r\n\r\n([\s\S]*?)\r\n--/.exec(body)?.[1]
      body = JSON.stringify({ ...(text && { text }), photo: /name="photo"; filename=/.test(body) })
    }
    return super.handle(method, url, headers, body)
  }

  /** Changes a card in whatever chat it is. One that still waits and says something else is a new one to look at. */
  decide(id: string, status: AssistantAction['status'], card: Partial<ActionCard> = {}, error: string | null = null): AssistantAction | undefined {
    let changed: AssistantAction | undefined
    this.chats = this.chats.map((chat) => ({
      ...chat,
      messages: chat.messages.map((message) => ({
        ...message,
        actions: message.actions.map((action) => (action.id === id ? (changed = { ...action, status, revision: action.revision + (status === 'proposed' ? 1 : 0), error, card: { ...action.card, ...card } }) : action)),
      })),
    }))
    return changed
  }
}
