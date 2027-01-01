import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fail, ok } from '../../../tests/support/fake-api'
import { addPage, isolateTests, open, settle } from '../../../tests/support/nuxt'
import type { AdminSection } from '../app/types/admin'
import * as admin from './fixtures/admin'
import { AdminApi } from './support/admin-api'
import { plain, type View } from './support/view'

isolateTests()
beforeEach(() => vi.useFakeTimers({ now: new Date('2026-12-31T21:30:00Z'), toFake: ['Date'] }))

const text = (view: View, testId: string) => plain(view.get(testId).text()).replace(/[\u2066\u2069]/g, '')
const withSections = (...sections: AdminSection[]) => new AdminApi().on('GET', '/admin/session', ok({ data: { ...admin.session, sections } }))
const claudeAt = (settings: Partial<typeof admin.claude.settings>, cost = 41_800_000) => ok({ data: { ...admin.claude, settings: { ...admin.claude.settings, ...settings }, total: { ...admin.claude.total, cost_micros: cost } } })

describe('the overview', () => {
  it('says how many people there are and what Claude costs', async () => {
    const view = await open('/en/admin', new AdminApi())
    expect(text(view, 'figures')).toBe('Users1,284214 new in 30 daysUsed it this week51240% of all usersGot started61%recorded a first transactionClaude this month$41.80of a $60 limit')
    // The day of the platform.
    expect(view.wrapper.text()).toMatch(/Thursday,? 31 December/)
    expect(view.wrapper.text()).toContain('214 in the last 30 days, 149 in the 30 before')
    expect(view.get('see-growth').attributes('href')).toBe('/en/admin/growth')
    const rows = view.get('signups').findAll('tbody tr').map((row) => row.text())
    expect(rows).toHaveLength(30)
    expect(rows.at(-1)).toBe('31 Dec16')
    expect(view.get('chart-mark').text()).toBe('16')
  })

  it('shows what the limit of Claude counts, and no cost as nothing', async () => {
    let view = await open('/en/admin', new AdminApi().read('/admin/ai', () => claudeAt({ counted_micros: 57_000_000 })))
    expect(text(view, 'claude-tile')).toContain('$57.00')
    view.wrapper.unmount()
    view = await open('/en/admin', new AdminApi().read('/admin/ai', () => claudeAt({}, 3000)))
    expect(text(view, 'claude-tile')).toContain('$0.003')
  })

  it('keeps the range in the address', async () => {
    const api = new AdminApi()
    const view = await open('/en/admin?days=90', api)
    expect(api.calls('GET', '/admin/growth').at(-1)?.query.get('days')).toBe('90')
    await view.get('range').get('[data-value="7"]').trigger('click')
    await settle()
    expect(view.path()).toBe('/en/admin?days=7')
    expect(view.get('range').get('[aria-pressed="true"]').text()).toBe('7 days')
    expect(api.calls('GET', '/admin/growth').at(-1)?.query.get('days')).toBe('7')
    await view.get('range').get('[data-value="30"]').trigger('click')
    await settle()
    expect(view.path()).toBe('/en/admin')
  })

  it('shows the newest users and changes, and who made them', async () => {
    const view = await open('/en/admin', new AdminApi())
    expect(view.get('newest-users').findAll('li')).toHaveLength(3)
    expect(view.get('audit-entries').findAll('[data-action]')).toHaveLength(3)
    expect(plain(view.get('audit-entries').text())).toContain('You · 22 Dec, ')
    expect(view.get('audit-entries').find('[data-detail]').exists()).toBe(false)
  })

  it('leaves the rest as it is when one part fails, and asks for that part again', async () => {
    const api = new AdminApi().read('/admin/growth', () => fail(500, 'server_error')).read('/admin/ai', () => fail(500, 'server_error'))
    const view = await open('/en/admin', api)
    expect(view.find('newest-users').exists()).toBe(true)
    expect(view.find('signups').exists()).toBe(false)
    api.read('/admin/ai', () => ok({ data: admin.claude }))
    await view.get('claude-tile').get('button').trigger('click')
    await settle()
    expect(text(view, 'claude-tile')).toContain('$41.80')
  })

  it('asks only for the sections it was given', async () => {
    const api = withSections('users', 'audit_log')
    const view = await open('/en/admin', api)
    expect(api.requests.map((request) => request.path).filter((path) => path.startsWith('/admin/')).sort()).toEqual(['/admin/audit-log', '/admin/session', '/admin/users'])
    for (const part of ['figures', 'attention', 'range', 'signups']) expect(view.find(part).exists()).toBe(false)
  })
})

describe('needs you', () => {
  it('names the new messages with the newest, and leads there once the page exists', async () => {
    addPage('/admin/feedback')
    const view = await open('/en/admin', new AdminApi())
    const item = view.get('attention').get('[data-item="feedback"]')
    expect(plain(item.text())).toBe('3 new messages from usersThe newest is a problem: The invoice PDF does not open on my phone')
    expect(item.get('a').attributes('href')).toBe('/en/admin/feedback')
    // Claude is at 70%: that is nothing to do.
    expect(view.get('attention').findAll('[data-item]').map((row) => row.attributes('data-item'))).toEqual(['feedback', 'system', 'limits'])
  })

  it('counts the background tasks that failed, and the workspaces close to a limit, and leads to both', async () => {
    addPage('/admin/system')
    const api = new AdminApi()
    const view = await open('/en/admin', api)
    expect(api.calls('GET', '/admin/system/failed-tasks')[0]!.query.get('limit')).toBe('1')
    const item = (key: string) => view.get('attention').get(`[data-item="${key}"]`)
    expect(plain(item('system').text())).toContain('2 background tasks failed')
    expect(plain(item('system').text())).toContain('The newest: 22 Dec')
    expect(item('system').get('a').attributes('href')).toBe('/en/admin/system')
    expect(plain(item('limits').text())).toBe('4 workspaces are close to a limitMessages to Claude: 3 · Storage: 1')
    expect(item('limits').get('a').attributes('href')).toBe('/en/admin/workspaces?near_limit=true')
  })

  it('counts in Arabic as Arabic does', async () => {
    const api = new AdminApi().read('/admin/feedback/summary', () => ok({ data: { ...admin.feedbackSummary, counts: { ...admin.feedbackSummary.counts, new: 2 } } }))
    expect((await open('/admin', api)).get('attention').text()).toContain('رسالتان جديدتان من المستخدمين')
  })

  it.each([
    ['is near its limit', claudeAt({}, 59_999_000), 'Claude used 99% of its limit'],
    ['is near its limit by what the limit counts', claudeAt({ counted_micros: 59_999_000 }), 'Claude used 99% of its limit'],
    ['stopped at its limit', claudeAt({ is_paused: true, paused_because: 'limit' }, 60_100_000), 'Claude reached its limit'],
    ['is switched off', claudeAt({ is_enabled: false, is_paused: true, paused_because: 'off' }), 'Claude is switched off'],
  ])('says that Claude %s', async (_name, answer, words) => {
    const view = await open('/en/admin', new AdminApi().read('/admin/ai', () => answer))
    expect(view.get('attention').get('[data-item="ai"]').text()).toContain(words)
  })

  it('is friendly when there is nothing', async () => {
    const quiet = { counts: { new: 0, planned: 1, done: 1, declined: 1 }, newest_new: null }
    const view = await open('/en/admin', new AdminApi().read('/admin/feedback/summary', () => ok({ data: quiet })).read('/admin/ai', () => claudeAt({ monthly_limit_micros: null })).read('/admin/system/failed-tasks', () => ok({ data: [], meta: { next_cursor: null, total: 0 } })).read('/admin/workspaces/near-limit', () => ok({ data: { workspaces: 0, metrics: [] } })))
    expect(view.get('nothing-to-do').text()).toBe('All is well. Nothing needs you now.')
    expect(text(view, 'claude-tile')).toContain('no limit')
  })

  it('never says that there is nothing when a source could not be asked', async () => {
    const api = new AdminApi().read('/admin/feedback/summary', () => fail(500, 'server_error'))
    const view = await open('/en/admin', api)
    expect(view.find('nothing-to-do').exists()).toBe(false)
    const failed = view.get('attention').get('[data-failed="feedback"]')
    expect(failed.text()).toContain('Messages: we could not check this.')
    api.read('/admin/feedback/summary', () => ok({ data: admin.feedbackSummary }))
    await failed.get('button').trigger('click')
    await settle()
    expect(view.get('attention').find('[data-item="feedback"]').exists()).toBe(true)
  })
})
