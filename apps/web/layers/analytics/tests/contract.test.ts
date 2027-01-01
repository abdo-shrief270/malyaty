import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/analytics'

describe('the numbers about people follow the contract', () => {
  it.each<[string, unknown[]]>([
    ['Growth', [data.growth(7), data.growth(), data.growth(90)]],
    ['UserActivity', [data.userActivity, data.noActivity]],
    ['WorkspaceActivity', [data.workspaceActivity]],
    ['ProductEvent', [{ name: 'screen.opened', module: 'invoicing', workspace_id: '01j', occurred_at: '2026-12-31T10:00:00.000Z' }]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
