import type { ContributionInput, Goal, GoalContribution, GoalInput } from '#layers/goals/app/types/goals'
import { fail, noContent, ok, type FakeHandler, type FakeResponse } from '../../../../tests/support/fake-api'
import { BudgetsApi, everyKey as otherKeys } from '../../../budgets/tests/support/budgets-api'
import * as data from '../fixtures/goals'

export const everyKey = [...otherKeys, ...data.goalKeys]

/** The routes of /packages/contracts/openapi/goals.yaml over lists in memory: enough of the rules for the screens. */
export class GoalsApi extends BudgetsApi {
  goals: Goal[] = data.goals
  contributions: Record<string, GoalContribution[]> = { [data.ids.aswan]: data.contributions }

  constructor(keys: string[] = everyKey) {
    super(keys)
    if (keys.includes('goals.view')) this.extend({ nav: [{ key: 'goals', route: '/app/goals', icon: 'target' }], widgets: [{ key: 'goals', size: 'md' }], quick_actions: keys.includes('goals.create') ? ['goal.contribution'] : [] })
    this.widgetData.goals = () => {
      const active = this.goals.filter((goal) => goal.status === 'active')
      return { goals: active.slice(0, 4), count: active.length }
    }

    this.on('GET', '/goals', (request) => {
      const wanted = request.query.get('filter[status]')?.split(',')
      return this.page(this.goals.filter((goal) => !wanted || wanted.includes(goal.status)), request)
    })
    this.on('POST', '/goals', ({ body }) => {
      const input = body as unknown as GoalInput
      const made = this.withAccount(data.goalOf({ id: this.makeOwnId(), name: input.name, target: input.target, saved: { ...input.target, amount: 0 }, target_on: input.target_on }), input.account_id)
      this.goals = [made, ...this.goals]
      return { status: 201, body: { data: made } }
    })
    const one = (answer: (found: Goal, body: Record<string, unknown>, params: string[]) => FakeResponse): FakeHandler => ({ body }, params) => {
      const found = this.goals.find((goal) => goal.id === params[0])
      return found ? answer(found, body ?? {}, params) : fail(404, 'not_found')
    }
    this.on('GET', '/goals/*', one((found) => ok({ data: found })))
    this.on('PATCH', '/goals/*', one((found, body) => {
      const { is_archived: isArchived, account_id: accountId, ...fields } = body as Partial<GoalInput> & { is_archived?: boolean }
      if (fields.target && fields.target.currency !== found.target.currency && this.contributions[found.id]?.length) return fail(409, 'goal_has_contributions')
      const status = isArchived === undefined ? found.status : isArchived ? 'archived' : 'active'
      const now = data.goalOf({ ...found, ...fields, saved: { ...found.saved, currency: fields.target?.currency ?? found.saved.currency }, status, can: { ...found.can, contribute: status !== 'archived' } })
      return ok({ data: this.put(accountId === undefined ? now : this.withAccount(now, accountId)) })
    }))
    this.on('DELETE', '/goals/*', one((found) => {
      this.goals = this.goals.filter((goal) => goal !== found)
      return noContent()
    }))
    this.on('GET', '/goals/*/contributions', (request, [id]) => this.page(this.contributions[id!] ?? [], request))
    this.on('POST', '/goals/*/contributions', (request, params) => this.keepOnce(request, () =>
      one((found, body) => {
        if (found.status === 'archived') return fail(409, 'goal_is_archived')
        const input = body as unknown as ContributionInput
        const made = data.contribution(this.makeOwnId(), input.amount.amount, input.contributed_on, { amount: input.amount, note: input.note, transaction_id: input.transaction_id })
        this.contributions = { ...this.contributions, [found.id]: [made, ...(this.contributions[found.id] ?? [])] }
        return { status: 201, body: { data: made, meta: { goal: this.count(found, input.amount.amount) } } }
      })(request, params)))
    this.on('DELETE', '/goals/*/contributions/*', one((found, _body, [, id]) => {
      const gone = this.contributions[found.id]?.find((item) => item.id === id)
      if (!gone) return fail(404, 'not_found')
      this.contributions = { ...this.contributions, [found.id]: this.contributions[found.id]!.filter((item) => item !== gone) }
      this.count(found, -gone.amount.amount)
      return noContent()
    }))
  }

  private keepOnce(request: Parameters<FakeHandler>[0], answer: () => FakeResponse): FakeResponse {
    const key = request.headers['idempotency-key']
    if (!key) return fail(400, 'no_key')
    const sent = JSON.stringify([request.path, request.body])
    const before = this.kept.get(key)
    if (before) return before.sent === sent ? before.answer : fail(422, 'idempotency_key_reused')
    const now = answer()
    if (now.status === 201) this.kept.set(key, { sent, answer: now })
    return now
  }

  private put(now: Goal): Goal {
    this.goals = this.goals.map((goal) => (goal.id === now.id ? now : goal))
    return now
  }

  private count(goal: Goal, amount: number): Goal {
    return this.put(data.goalOf({ ...goal, saved: { ...goal.saved, amount: goal.saved.amount + amount } }))
  }

  private withAccount(goal: Goal, id: string | null): Goal {
    const account = this.accounts.find((item) => item.id === id)
    return { ...goal, account: account ? { id: account.id, name: account.name } : null }
  }
}

/** Somebody who may only look. */
export function goalViewer(...more: string[]): GoalsApi {
  const api = new GoalsApi(['goals.view', 'transactions.view', 'accounts.view', ...more])
  const nothing = { update: false, delete: false, contribute: false }
  api.goals = data.goals.map((goal) => ({ ...goal, can: nothing }))
  api.contributions = { [data.ids.aswan]: data.contributions.map((item) => ({ ...item, can: { delete: false } })) }
  return api
}
