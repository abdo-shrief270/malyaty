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

const answer = (method: string, path: string, body?: object) => (new ScheduledApi().handle(method, `/api/v1${path}`, headers, body ? JSON.stringify(body) : null).body as { data: unknown }).data

describe('what the tests use follows the contract', () => {
  it.each<[string, unknown[]]>([
    ['ScheduledItem', [...data.items, answer('POST', '/scheduled-items', input)]],
    ['ScheduledItemInput', [input, { title: 'Films' }, { schedule }]],
    ['ScheduleInput', [schedule]],
    ['ScheduledOccurrence', [...data.occurrences, answer('POST', `/scheduled-occurrences/${data.ids.rentLate}/confirm`, {}), answer('POST', `/scheduled-occurrences/${data.ids.rentLate}/skip`)]],
    ['UpcomingWidget', [(new ScheduledApi().handle('GET', '/api/v1/dashboard?keys=upcoming', headers, null).body as { widgets: { data: unknown }[] }).widgets[0]!.data]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
