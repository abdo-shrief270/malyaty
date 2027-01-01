import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as admin from './fixtures/admin'

// The fixtures of the panel's tests follow /packages/contracts/openapi/admin.yaml.
const list = <T extends object>(rows: T[], ...detail: string[]) => rows.map((row) => Object.fromEntries(Object.entries(row).filter(([key]) => !detail.includes(key))))

describe('admin fixtures follow the contract', () => {
  it.each<[string, unknown[]]>([
    ['AdminSession', [admin.session]],
    ['AdminUser', list(admin.users, 'workspaces', 'devices', 'support_note')],
    ['AdminUserDetail', admin.users],
    ['AdminWorkspace', list(admin.workspaces, 'members', 'usage', 'modules')],
    ['AdminWorkspaceDetail', admin.workspaces],
    ['AdminWorkspaceModule', admin.workspaceModules],
    ['AdminPlan', admin.plans],
    ['AdminPlanOptions', [admin.planOptions]],
    ['AdminModule', admin.modules],
    ['AdminAuditEntry', [...admin.audit, ...admin.laterAudit]],
    ['AdminAi', [admin.claude]],
    ['AdminUserAi', [admin.userClaude]],
    ['FailedTask', admin.failedTasks.data],
    ['StartedImpersonation', [admin.startedImpersonation]],
  ])('%s', (schema, values) => {
    expect(values.length).toBeGreaterThan(0)
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })

  it('would notice a field that is not in the contract', () => {
    expect(errorsOf('AdminUser', { ...admin.sara, password: 'x' })).not.toEqual([])
  })
})
