import { describe, expect, it } from 'vitest'
import * as data from '../fixtures/data'
import { capabilities, errorsOf } from '../support/contract'
import { challenged, fail, signedIn } from '../support/fake-api'

// The fixtures the other tests build on, checked against the real contract (tests/support/contract.ts). A contract
// change that the web app has not followed fails here.

describe('fixtures follow the contract', () => {
  it.each<[string, unknown[]]>([
    ['User', [data.user]],
    ['AuthResult', [signedIn(data.user), challenged()]],
    ['Workspace', [data.personal, data.shop]],
    ['Role', data.roles],
    ['Member', data.members],
    ['Invitation', [data.invitation]],
    ['Activity', data.activity],
    ['Device', data.devices],
    ['AccountDeletion', [data.accountDeletion]],
    ['DataExport', [data.dataExport]],
    ['Module', [...data.modules, data.pausedModule]],
    ['UiPrefs', [data.uiPrefs]],
    ['Impersonation', [data.impersonation]],
    ['Error', [fail(422, 'module_required', { dependants: ['goals'] }).body]],
    ['ValidationError', [fail(422, 'validation_failed', { fields: { email: ['Required.'] } }).body]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })

  it.each([
    ['empty', data.emptyCapabilities],
    ['full', data.fullCapabilities],
    ['viewer', data.viewerCapabilities],
    ['with a paused module', data.pausedCapabilities],
  ])('capabilities: %s', (_name, value) => {
    capabilities(value)
    expect(capabilities.errors).toBeNull()
  })

  it('would notice a field that is not in the contract', () => {
    expect(errorsOf('User', { ...data.user, nickname: 'x' })).not.toEqual([])
  })
})
