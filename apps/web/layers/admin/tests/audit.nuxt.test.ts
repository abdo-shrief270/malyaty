import { describe, expect, it } from 'vitest'
import { ok } from '../../../tests/support/fake-api'
import { addPage, isolateTests, open, settle } from '../../../tests/support/nuxt'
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

  it('reads the later changes as sentences too, and links what has a page', async () => {
    addPage('/admin/announcements')
    addPage('/admin/feedback/:id()')
    const view = await open('/en/admin/audit-log', new AdminApi().read('/admin/audit-log', () => ok({ data: admin.laterAudit, meta: { next_cursor: null } })))
    const entries = rows(view)
    expect(entries['module.paused']).toContain('Feature paused for everyone · Time tracking')
    expect(entries['module.paused']).toContain('Message in English: We are fixing the timer.')
    expect(entries['workspace.allowance_given']).toContain('What: Storage')
    expect(entries['workspace.allowance_given']).toContain('How much more: 1.5 GB')
    expect(entries['workspace.allowance_given']).toContain('Until: No end date')
    expect(entries['user.note_changed']).toContain('Removed: yes')
    expect(entries['system.task_retried']).toContain('How many: 4')
    expect(entries['announcement.updated']).toContain('Who sees it: from Everybody to Freelance work')
    expect(entries['announcement.updated']).toContain('Published: from no to yes')
    expect(entries['announcement.updated']).toMatch(/Until: from .+ to nothing/)
    const link = (action: string) => view.get('audit-entries').get(`[data-action="${action}"]`).find('a').attributes('href')
    expect(link('module.paused')).toBe('/en/admin/modules')
    expect(link('announcement.updated')).toBe('/en/admin/announcements')
    expect(link('feedback.updated')).toBe(`/en/admin/feedback/${admin.laterAudit.at(-1)!.subject!.id}`)
  })

  it('has words for a task, a page and the limit of Claude, and says of something new only what it is', async () => {
    const entries = rows(await open('/en/admin/audit-log', new AdminApi().read('/admin/audit-log', () => ok({ data: admin.laterAudit, meta: { next_cursor: null } }))))
    expect(entries['system.task_removed']).toContain('Task: Send a sign-up confirmation')
    expect(entries['announcement.created']).toContain('In English: Invoices are here')
    expect(entries['announcement.created']).toContain('Who sees it: Companies')
    expect(entries['announcement.created']).toContain('Opens: Invoices')
    // What stayed empty is no change.
    expect(entries['announcement.created']).not.toContain('nothing')
    expect(entries['ai.settings_changed']).toContain('Limit for a month: from no limit to $62.50')
  })

  it('names every field it may meet, in both languages', async () => {
    const api = new AdminApi().read('/admin/audit-log', () => ok({ data: [...admin.audit, ...admin.laterAudit], meta: { next_cursor: null } }))
    for (const path of ['/en/admin/audit-log', '/admin/audit-log']) {
      const view = await open(path, api)
      expect(view.get('audit-entries').text()).not.toMatch(/admin\.audit|[a-z]+_[a-z]+[: ]|\/app\/|undefined|null|\[object/)
      view.wrapper.unmount()
    }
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

  it('keeps its last day while another one is half typed, and says so', async () => {
    const api = new AdminApi()
    const view = await open('/en/admin/audit-log?to=2026-12-20', api)
    const field = view.wrapper.get('input[name="to"]')
    const before = api.calls('GET', '/admin/audit-log').length
    const isBad = (badInput: boolean) => Object.defineProperty(field.element, 'validity', { value: { badInput }, configurable: true })
    isBad(true)
    await field.setValue('')
    await settle()
    expect(view.path()).toContain('to=2026-12-20')
    expect(api.calls('GET', '/admin/audit-log')).toHaveLength(before)
    expect(field.attributes('aria-invalid')).toBeUndefined()
    await field.trigger('blur')
    expect(field.attributes('aria-invalid')).toBe('true')
    expect(view.get('filters').text()).toContain('Type the whole date, or leave it empty.')
    // Emptied for good: the browser says nothing when a field that was empty to it still is.
    isBad(false)
    await field.trigger('blur')
    await settle()
    expect(field.attributes('aria-invalid')).toBeUndefined()
    expect(view.path()).not.toContain('to=')
  })
})
