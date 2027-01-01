import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/notifications'

// The fixtures of this layer's tests follow /packages/contracts/openapi/notifications.yaml.
describe('what the tests use follows the contract', () => {
  it.each<[string, unknown[]]>([
    ['Notification', [...data.notifications('en'), ...data.notifications('ar'), data.budgetNotice('en'), data.budgetNotice('ar')]],
    ['NotificationPreferencesResponse', [{ data: data.preferences('en') }, { data: data.preferences('ar') }]],
    ['PushDevice', [data.thisComputer, data.phone]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
