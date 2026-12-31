import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/time'
import { TimeApi } from './support/time-api'

// The fixtures of this layer's tests, and what its forms send, follow /packages/contracts/openapi/time_tracking.yaml.
const headers = { 'x-workspace-id': '01jtest0000000000000000010' }
const answer = (method: string, path: string, body?: object) => new TimeApi().handle(method, `/api/v1${path}`, headers, body ? JSON.stringify(body) : null).body as Record<string, unknown>
const input = { project_id: data.website.id, worked_on: '2026-12-22', minutes: 75, note: null, billable: true }

describe('what the tests use follows the contract', () => {
  it.each<[string, unknown[]]>([
    ['TimeEntry', data.entries],
    ['TimeEntryResponse', [answer('POST', '/time-entries', input), answer('PATCH', `/time-entries/${data.ids.layout}`, { note: 'x' })]],
    ['TimeTotals', [(answer('GET', '/time-entries').meta as { totals: unknown }).totals]],
    ['TimeWeekWidget', [(answer('GET', '/dashboard?keys=time_week').widgets as { data: unknown }[])[0]!.data]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
