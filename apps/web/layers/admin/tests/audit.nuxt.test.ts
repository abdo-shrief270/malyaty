import { describe, expect, it } from 'vitest'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as admin from './fixtures/admin'
import { AdminApi } from './support/admin-api'
import { plain, type View } from './support/view'

isolateTests()

const rows = (view: View) => Object.fromEntries(view.get('audit-entries').findAll('[data-action]').map((row) => [row.attributes('data-action'), plain(row.text())]))

describe('the audit log', () => {
  it('reads as sentences', async () => {
    const entries = rows(await open('/en/admin/audit-log', new AdminApi()))
    expect(entries['impersonation.started']).toContain('Reason: Ticket 1482: she cannot find an invoice')
    expect(entries['impersonation.stopped']).toContain('How it ended: ended by the super-admin')
    expect(entries['impersonation.stopped']).not.toContain('impersonation:')
    expect(entries['workspace.plan_changed']).toContain('Plan: from free to pro_yearly')
    expect(entries['workspace.module_enabled']).toContain('Turned together: Budgets and Goals')
    expect(entries['super_admin.granted']).toContain('From the console')
    // Only the limits that differ, with null as "no limit".
    expect(entries['plan.updated']).toContain('Features: from All to Budgets and Goals')
    expect(entries['plan.updated']).toContain('Messages to Claude: from 100 to 500')
    expect(entries['plan.updated']).toContain('Members: from 5 to no limit')
    expect(entries['plan.updated']).not.toContain('Storage')
  })

  it('links the subject, except a plan that is gone', async () => {
    const view = await open('/en/admin/audit-log', new AdminApi())
    const links = (action: string) => view.get('audit-entries').get(`[data-action="${action}"]`).findAll('a').map((link) => link.attributes('href'))
    expect(links('user.suspended')).toEqual([`/en/admin/users/${admin.ids.karim}`])
    expect(links('plan.deleted')).toEqual([])
  })

  it('filters by the address, with the days of the reader as exact moments', async () => {
    const api = new AdminApi()
    await open(`/en/admin/audit-log?action=impersonation.&subject_type=user&subject_id=${admin.ids.sara}&from=2026-12-20&to=2026-12-22`, api)
    const query = Object.fromEntries(api.calls('GET', '/admin/audit-log')[0]!.query)
    expect(query).toMatchObject({ 'filter[action]': 'impersonation.', 'filter[subject_type]': 'user', 'filter[subject_id]': admin.ids.sara })
    expect(query['filter[created_at][from]']).toBe(new Date('2026-12-20T00:00:00').toISOString())
    expect(query['filter[created_at][to]']).toBe(new Date('2026-12-22T23:59:59.999').toISOString())
  })

  it('forgets the one subject when another kind is chosen', async () => {
    const view = await open(`/en/admin/audit-log?subject_type=user&subject_id=${admin.ids.sara}`, new AdminApi())
    expect(view.get('one-subject').text()).toContain('sara@example.com')
    await view.wrapper.get('select[name="subject_type"]').setValue('plan')
    await settle()
    expect(view.path()).toBe('/en/admin/audit-log?subject_type=plan')
  })
})
