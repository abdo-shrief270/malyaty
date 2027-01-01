import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/goals'
import { GoalsApi } from './support/goals-api'

// The fixtures of this layer's tests follow /packages/contracts/openapi/goals.yaml.
const headers = { 'x-workspace-id': '01jtest0000000000000000010', 'idempotency-key': 'one' }
const answer = (method: string, path: string, body?: object) => new GoalsApi().handle(method, `/api/v1${path}`, headers, body ? JSON.stringify(body) : null).body as Record<string, unknown>
const added = answer('POST', `/goals/${data.ids.aswan}/contributions`, { amount: data.egp(5), contributed_on: data.today, note: null, transaction_id: null }) as { data: unknown; meta: { goal: unknown } }

describe('what the tests use follows the contract', () => {
  it.each<[string, unknown[]]>([
    ['Goal', [...data.goals, added.meta.goal]],
    ['GoalResponse', [answer('POST', '/goals', { name: 'x', target: data.egp(100), target_on: null, account_id: data.ids.account }), answer('PATCH', `/goals/${data.ids.aswan}`, { is_archived: true })]],
    ['GoalContribution', [...data.contributions, added.data]],
    ['GoalsWidget', [(answer('GET', '/dashboard?keys=goals') as { widgets: { data: unknown }[] }).widgets[0]!.data]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
