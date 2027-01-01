import { describe, expect, it } from 'vitest'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as admin from '../../admin/tests/fixtures/admin'
import { AdminApi } from '../../admin/tests/support/admin-api'
import * as data from './fixtures/analytics'

isolateTests()

const plain = (text: string): string => text.replace(/[\u200e\u200f\u2066-\u2069]/g, '')

describe('the growth page', () => {
  it('shows sign-ups, steps, use and who came back', async () => {
    const api = new AdminApi().read('/admin/modules', () => ok({ data: admin.modules, meta: { workspaces: 1240 } }))
    const view = await open('/en/admin/growth', api)
    expect(view.get('signups').findAll('tbody tr')).toHaveLength(30)
    expect(view.wrapper.text()).toContain('Most stop before the first transaction: 44 people')
    expect(view.get('steps').findAll('li').map((row) => row.text())).toEqual(['Signed up214 · 100%', 'Confirmed their email188 · 88%', 'Set up a workspace175 · 82%', 'Recorded a first transaction131 · 61%', 'Came back after a week107 · 50%'])

    const uses = view.get('uses').findAll('li').map((row) => row.text())
    expect(uses.slice(0, 2)).toEqual(['Transactions498 · 97%', 'Reports301 · 59%'])
    // There, and nobody used it.
    expect(uses).toContain('Budgets0 · 0%')

    const weeks = view.get('retention').findAll('tbody tr').map((row) => row.findAll('td').map((cell) => cell.get('span:not([aria-hidden])').text()))
    expect(weeks[1]).toEqual(['30 Nov', '37', '62%', '54%', '46%', 'not yet'])
  })

  it('reads in Arabic, with the days from left to right', async () => {
    const view = await open('/admin/growth', new AdminApi())
    expect(plain(view.wrapper.text())).toContain('أكثرهم يتوقف قبل أول معاملة: 44 شخصًا')
    const chart = view.get('signups')
    expect(chart.get('[aria-hidden="true"]').attributes('dir')).toBe('ltr')
    expect(chart.findAll('tbody th')[0]!.text()).toBe('2 ديسمبر')
  })

  it('keeps range and type of account in the address, and drops what the API would refuse', async () => {
    const api = new AdminApi()
    const view = await open('/en/admin/growth?days=12&account_type=company', api)
    const asked = () => Object.fromEntries(api.calls('GET', '/admin/growth').at(-1)!.query)
    expect(asked()).toEqual({ days: '30', account_type: 'all' })
    await view.get('account-type').get('[data-value="freelance"]').trigger('click')
    await view.get('range').get('[data-value="90"]').trigger('click')
    await settle()
    expect(view.path()).toBe('/en/admin/growth?days=90&account_type=freelance')
    expect(asked()).toEqual({ days: '90', account_type: 'freelance' })
  })

  it('names no step where most stop when two lose as many', async () => {
    const api = new AdminApi().read('/admin/growth', () => ok({ data: { ...data.growth(), steps: data.growth().steps.map((step, index) => ({ ...step, count: [20, 15, 10, 8, 4][index]! })) } }))
    const view = await open('/en/admin/growth', api)
    expect(view.find('steps').exists()).toBe(true)
    expect(view.wrapper.text()).not.toContain('Most stop')
  })

  it('does not say that nobody came back before anybody could', async () => {
    const view = await open('/en/admin/growth?days=7', new AdminApi())
    expect(view.get('steps').get('[data-row="came_back"]').text()).toBe('Came back after a weeknot yet')
  })

  it('has words for a new product', async () => {
    const nothing = { ...data.growth(), users: { total: 0, new: 0, new_before: 0 }, active: { week: 0, share: 0 }, modules: [], retention: [{ week_start: '2026-12-14', people: 0, after: [0, null, null, null] }] }
    const api = new AdminApi().read('/admin/growth', () => ok({ data: { ...nothing, signups: nothing.signups.map((day) => ({ ...day, count: 0 })), steps: nothing.steps.map((step) => ({ ...step, count: 0 })) } }))
    const view = await open('/en/admin/growth', api)
    expect(view.wrapper.text()).toContain('Nobody signed up in this time.')
    expect(view.wrapper.text()).toContain('Nothing was used this week.')
    expect(view.get('retention').text()).toContain('–')
    expect(view.wrapper.text()).not.toMatch(/NaN|Infinity/)
  })

  it('goes without the list of features when that fails, and says when the numbers do', async () => {
    const api = new AdminApi().read('/admin/modules', () => fail(500, 'server_error'))
    const view = await open('/en/admin/growth', api)
    expect(view.get('uses').findAll('li')).toHaveLength(6)
    api.read('/admin/growth', () => fail(500, 'server_error'))
    await view.get('range').get('[data-value="7"]').trigger('click')
    await settle()
    expect(view.find('error-state').exists()).toBe(true)
    api.read('/admin/growth', () => ok({ data: data.growth(7) }))
    await view.get('error-state').get('button').trigger('click')
    await settle()
    expect(view.find('steps').exists()).toBe(true)
  })

  it('is closed without its section', async () => {
    const api = new AdminApi().on('GET', '/admin/session', ok({ data: { ...admin.session, sections: ['users'] } }))
    const view = await open('/en/admin/growth', api)
    expect(view.find('admin-forbidden').exists()).toBe(true)
    expect(api.calls('GET', '/admin/growth')).toHaveLength(0)
  })
})
