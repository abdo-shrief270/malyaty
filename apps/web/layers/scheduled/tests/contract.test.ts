import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import * as data from './fixtures/scheduled'
import { ScheduledApi } from './support/scheduled-api'

// The fixtures of this layer's tests, and what its forms send, follow /packages/contracts/openapi/scheduled.yaml.
const headers = { 'x-workspace-id': '01jtest0000000000000000010', 'idempotency-key': 'one' }
const { frequency, interval, starts_on, ends_on, total_occurrences } = data.items[2]!.schedule
const schedule = { frequency, interval, starts_on, ends_on, total_occurrences }
const input = { kind: 'subscription', title: 'Films', amount: data.egp(20_000), account_id: accountIds.bank, category_id: null, contact_id: null, posting_mode: 'auto', schedule }

const planInputs = {
  loan: { kind: 'loan', title: 'Car', account_id: accountIds.bank, contact_id: null, direction: 'outflow', loan: data.plans[0]!.plan!.loan, paid_before: 0, schedule: { ...schedule, ends_on: null } },
  card: { kind: 'card_installment', title: 'Phone', account_id: accountIds.card, category_id: null, contact_id: null, amount: data.egp(50_000), fee: data.egp(5_000), paid_before: 0, schedule },
  gameya: { kind: 'gameya', title: 'Circle', account_id: accountIds.bank, contact_id: null, amount: data.egp(50_000), turn: 4, paid_before: 1, schedule },
}
const { amount: _amount, ...withoutAmount } = planInputs.card
/** Of what was bought, in place of an amount. */
const ofPurchase = { ...withoutAmount, purchase_id: new ScheduledApi().transactions[0]!.id }
const previewed = (input: Record<string, unknown>) => {
  const { schedule: days, ...terms } = input
  return (answer('POST', '/scheduled-items/preview', { ...(days as object), ...terms }) as { plan: unknown }).plan
}
const withPlans = (method: string, path: string, body?: object) => (ScheduledApi.withPlans().handle(method, `/api/v1${path}`, headers, body ? JSON.stringify(body) : null).body as { data: unknown }).data
const answer = (method: string, path: string, body?: object) => (new ScheduledApi().handle(method, `/api/v1${path}`, headers, body ? JSON.stringify(body) : null).body as { data: unknown }).data

describe('what the tests use follows the contract', () => {
  it.each<[string, unknown[]]>([
    ['ScheduledItem', [...data.items, ...data.plans, answer('POST', '/scheduled-items', input), ...Object.values(planInputs).map((one) => answer('POST', '/scheduled-items', one)), withPlans('POST', `/scheduled-items/${data.ids.car}/early-settle`, {})]],
    ['ScheduledItemInput', [input, { title: 'Films' }, { schedule }, ...Object.values(planInputs)]],
    ['SchedulePlanPreview', [...Object.values(planInputs), ofPurchase].map(previewed)],
    ['ScheduleInput', [schedule]],
    ['ScheduledOccurrence', [...data.occurrences, ...data.planOccurrences, answer('POST', `/scheduled-occurrences/${data.ids.rentLate}/confirm`, {}), answer('POST', `/scheduled-occurrences/${data.ids.rentLate}/skip`)]],
    ['UpcomingWidget', [(new ScheduledApi().handle('GET', '/api/v1/dashboard?keys=upcoming', headers, null).body as { widgets: { data: unknown }[] }).widgets[0]!.data]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
