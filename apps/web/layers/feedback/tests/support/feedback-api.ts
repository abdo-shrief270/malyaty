import type { AdminFeedbackDetail, FeedbackIdea, FeedbackItem } from '#layers/feedback/app/types/feedback'
import { fail, noContent, ok, type FakeApi } from '../../../../tests/support/fake-api'
import { AdminApi } from '../../../admin/tests/support/admin-api'
import * as data from '../fixtures/feedback'

const page = (rows: unknown[]) => ok({ data: rows, meta: { next_cursor: null } })

/** The user's side of /packages/contracts/openapi/feedback.yaml. */
export function withFeedback<T extends FakeApi>(api: T): T & { mine: FeedbackItem[]; ideas: FeedbackIdea[] } {
  const state = Object.assign(api, { mine: data.mine, ideas: data.ideas })
  let made = 50
  const refused = () => (api.headers['X-Impersonation'] ? fail(403, 'impersonation_forbidden') : null)
  const vote = (id: string | undefined, has: boolean) => {
    const idea = state.ideas.find((item) => item.id === id)
    if (!idea) return fail(404, 'not_found')
    const next = { ...idea, has_voted: has, votes: idea.votes + Number(has) - Number(idea.has_voted) }
    state.ideas = state.ideas.map((item) => (item.id === id ? next : item))
    return ok({ data: next })
  }
  api.on('GET', '/feedback', ({ query }) => page(query.get('scope') === 'ideas' ? state.ideas : state.mine))
  api.on('POST', '/feedback', ({ body }) => {
    const item = { id: data.id(++made), kind: body?.kind, title: body?.title, body: body?.body ?? null, status: 'new', is_public: false, votes: 0, answer: null, answered_at: null, created_at: '2026-12-31T12:00:00Z' } as FeedbackItem
    state.mine = [item, ...state.mine]
    return refused() ?? { status: 201, body: { data: item } }
  })
  api.on('DELETE', '/feedback/*', (_request, [id]) => {
    state.mine = state.mine.filter((item) => item.id !== id)
    return refused() ?? noContent()
  })
  api.on('POST', '/feedback/*/vote', (_request, [id]) => refused() ?? vote(id, true))
  api.on('DELETE', '/feedback/*/vote', (_request, [id]) => refused() ?? vote(id, false))
  return state
}

/** The panel's side. */
export class AdminFeedbackApi extends AdminApi {
  messages: AdminFeedbackDetail[] = data.messages
  summary = data.summary
  /** The sender can be written to. */
  emailed = true

  constructor() {
    super()
    const change = (id: string | undefined, values: Partial<AdminFeedbackDetail>) => {
      this.messages = this.messages.map((item) => (item.id === id ? { ...item, ...values } : item))
      return this.messages.find((item) => item.id === id)
    }
    const found = (item: AdminFeedbackDetail | undefined, more: object = {}) => (item ? ok({ data: item, ...more }) : fail(404, 'not_found'))
    const of = (query: URLSearchParams) => (item: AdminFeedbackDetail) => (query.get('filter[user_id]') ?? item.user?.id) === item.user?.id
    this.read('/admin/feedback', ({ query }) => {
      const is = (name: 'status' | 'kind', value: string) => (query.get(`filter[${name}]`) ?? value) === value
      const search = (query.get('search') ?? '').toLowerCase()
      return page(this.messages.filter((item) => of(query)(item) && is('status', item.status) && is('kind', item.kind) && `${item.title} ${item.user?.name}`.toLowerCase().includes(search)))
    })
    this.read('/admin/feedback/*', (_request, [id]) => found(this.messages.find((item) => item.id === id)))
    this.read('/admin/feedback/summary', ({ query }) => {
      if (!query.has('filter[user_id]')) return ok({ data: this.summary })
      const theirs = this.messages.filter(of(query))
      const count = (status: string) => theirs.filter((item) => item.status === status).length
      return ok({ data: { counts: { new: count('new'), planned: count('planned'), done: count('done'), declined: count('declined') }, waiting: theirs.filter((item) => item.status === 'new' && !item.answered_at).length, newest_new: null } })
    })
    this.write('PATCH', '/admin/feedback/*', ({ body }, [id]) => found(change(id, body as Partial<AdminFeedbackDetail>)))
    this.write('POST', '/admin/feedback/*/answer', ({ body }, [id]) => found(change(id, { answer: String(body?.answer), answered_at: '2026-12-31T18:00:00Z', answer_emailed: this.emailed }), { meta: { emailed: this.emailed } }))
  }
}
