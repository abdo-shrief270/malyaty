import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import { ids as contactIds } from '../../contacts/tests/fixtures/contacts'
import * as data from './fixtures/projects'
import { ProjectsApi } from './support/projects-api'

// The fixtures of this layer's tests, and what its forms send, follow /packages/contracts/openapi/projects.yaml.
const headers = { 'x-workspace-id': '01jtest0000000000000000010', 'idempotency-key': 'one' }
const answer = (method: string, path: string, body?: object) => new ProjectsApi().handle(method, `/api/v1${path}`, headers, body ? JSON.stringify(body) : null).body
const input = { contact_id: contactIds.delta, name: 'Shop', status: 'active', billing_type: 'hourly', currency: 'EGP', contract_amount: null, hourly_rate: data.egp(40_000), budget: null, starts_on: null, ends_on: null, notes: null }
const stages = `/projects/${data.ids.website}/milestones`

describe('what the tests use follows the contract', () => {
  it.each<[string, unknown[]]>([
    ['Project', data.projects.map(data.summaryOf)],
    ['ProjectWithMilestones', data.projects],
    ['ProjectSaved', [answer('POST', '/projects', input), answer('PATCH', `/projects/${data.ids.website}`, { name: 'x' })]],
    ['MilestoneResponse', [answer('POST', stages, { title: 'Extra', amount: data.egp(100), due_on: null }), answer('POST', `${stages}/${data.ids.launch}/due`)]],
    ['Profitability', [data.profitability()]],
    ['ActiveProjectsWidget', [(answer('GET', '/dashboard?keys=projects_active') as { widgets: { data: unknown }[] }).widgets[0]!.data]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
