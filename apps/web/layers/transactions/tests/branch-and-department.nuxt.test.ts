import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests } from '../../../tests/support/nuxt'
import { closed, egp, ids as unitIds, oldShop } from '../../branches/tests/fixtures/branches'
import { BranchesApi, everyKey } from '../../branches/tests/support/branches-api'
import type { EntryInput } from '../app/types/transactions'
import { transaction } from './fixtures/transactions'
import { onFixtureDay, openPage, type Page } from './support/view'

// The optional fields `transaction.branch`, of a whole entry, and `transaction.department`, of its parts.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const field = (view: Page, name: string) => view.wrapper.find(`[data-testid="transaction-form"] select[name="${name}"]`)
const chosen = (view: Page, name = 'branch') => (field(view, name).element as HTMLSelectElement).value
const save = (view: Page) => view.submit('transaction-form')
const sent = (api: BranchesApi, path = '/transactions') => api.calls('POST', path)[0]!.body as EntryInput
const off = () => new BranchesApi(everyKey.filter((key) => !/^(branches|departments)\./.test(key)))
const withUnits = (api: BranchesApi): BranchesApi => {
  const made = transaction(unitIds.inMaadi, egp(50_000), { occurred_on: '2026-12-20', description: 'Signs', branch_id: unitIds.maadi })
  api.transactions = [{ ...made, lines: made.lines.map((line) => ({ ...line, department_id: unitIds.marketing })) }, ...api.transactions]
  return api
}

describe('the branch of a new entry', () => {
  it('is that of the account, also after another account is chosen', async () => {
    const api = new BranchesApi()
    const view = await openPage('/en/app/transactions/new', api)
    await view.account('account', 'Pocket')
    expect([chosen(view), view.text('transaction-form')]).toEqual([unitIds.maadi, expect.stringContaining('The branch of this account.')])
    await view.account('account', 'Phone')
    expect(chosen(view)).toBe(unitIds.nasr)
    await view.fill({ amount: '600' })
    await save(view)
    expect(sent(api).branch_id).toBe(unitIds.nasr)
  })

  it('stays as somebody chose it', async () => {
    const api = new BranchesApi()
    const view = await openPage('/en/app/transactions/new', api)
    await view.account('account', 'Pocket')
    await field(view, 'branch').setValue('')
    await view.account('account', 'Phone')
    expect(chosen(view)).toBe('')
    await view.fill({ amount: '600' })
    await save(view)
    expect(sent(api).branch_id).toBeNull()
  })

  it('is not said for an account that has none, or has an archived one', async () => {
    const api = new BranchesApi()
    api.branches = [{ ...oldShop, accounts: api.branches[0]!.accounts }]
    const view = await openPage('/en/app/transactions/new', api)
    await view.account('account', 'Pocket')
    expect(field(view, 'branch').findAll('option').map((option) => option.text())).toEqual(['No branch'])
    await view.fill({ amount: '600' })
    await save(view)
    expect(sent(api)).not.toHaveProperty('branch_id')
  })

  it('is no change of its own: leaving asks nothing', async () => {
    const view = await openPage('/en/app/transactions/new', new BranchesApi())
    expect(chosen(view)).not.toBe('')
    await view.press('transaction-cancel')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
  })

  it('is there on a transfer, which has no department', async () => {
    const api = new BranchesApi()
    const view = await openPage('/en/app/transactions/new?type=transfer', api)
    await view.account('from', 'Pocket')
    await view.account('to', 'Salary')
    expect([chosen(view), field(view, 'department').exists()]).toEqual([unitIds.maadi, false])
    await view.fill({ amount: '600' })
    await save(view)
    expect(sent(api, '/transactions/transfer').branch_id).toBe(unitIds.maadi)
  })
})

describe('the department', () => {
  it('goes with every part, also one that is added later', async () => {
    const api = new BranchesApi()
    const view = await openPage('/en/app/transactions/new?type=expense', api)
    expect(view.text('more-fields')).toBe('More: contact, department, tags, files')
    expect(field(view, 'department').findAll('option').map((option) => option.text())).toEqual(['No department', 'Sales', 'Sales › Marketing', 'Warehouse', 'Office'])
    await field(view, 'department').setValue(unitIds.marketing)
    await view.fill({ amount: '30' })
    await view.press('split-start')
    for (const [at, part] of view.wrapper.findAll('[data-testid="split-line"] [data-testid="money-input"]').entries()) await part.setValue(at ? '20' : '10')
    await save(view)
    expect(sent(api).lines!.map((line) => line.department_id)).toEqual([unitIds.marketing, unitIds.marketing])
  })

  it('shows what the API refuses next to it, as the branch does', async () => {
    const api = new BranchesApi()
    api.on('POST', '/transactions', fail(422, 'validation_failed', { fields: { 'lines.0.department_id': ['This department is archived.'], branch_id: ['This branch is archived.'] } }))
    const view = await openPage('/en/app/transactions/new?type=expense', api)
    await view.fill({ amount: '600' })
    await save(view)
    expect(view.text('more')).toContain('This department is archived.')
    expect(view.text('transaction-form')).toContain('This branch is archived.')
    expect(view.has('form-error')).toBe(false)
  })
})

describe('a record that has them', () => {
  it('shows them on its page', async () => {
    const view = await openPage(`/en/app/transactions/${unitIds.inMaadi}`, withUnits(new BranchesApi()))
    expect([view.text('branch'), view.text('department')]).toEqual([expect.stringContaining('Maadi'), expect.stringContaining('Marketing')])
  })

  it('gives them up when they are cleared', async () => {
    const api = withUnits(new BranchesApi())
    const view = await openPage(`/en/app/transactions/${unitIds.inMaadi}/edit`, api)
    expect([chosen(view), chosen(view, 'department')]).toEqual([unitIds.maadi, unitIds.marketing])
    // Another account does not move what is recorded.
    await view.account('account', 'Phone')
    expect(chosen(view)).toBe(unitIds.maadi)
    await field(view, 'branch').setValue('')
    await field(view, 'department').setValue('')
    await save(view)
    expect(api.calls('PATCH', `/transactions/${unitIds.inMaadi}`)[0]!.body).toMatchObject({ branch_id: null, lines: [{ department_id: null }] })
  })

  it('keeps an archived one among the choices', async () => {
    const api = withUnits(new BranchesApi())
    api.branches = api.branches.map((one) => ({ ...one, is_archived: true }))
    api.departments = [...api.departments, closed]
    const view = await openPage(`/en/app/transactions/${unitIds.inMaadi}/edit`, api)
    expect(field(view, 'branch').findAll('option').map((option) => option.text())).toEqual(['No branch', 'Maadi'])
    expect(field(view, 'department').text()).not.toContain('Closed')
  })

  it('keeps them where the features are off', async () => {
    const api = withUnits(off())
    const view = await openPage(`/en/app/transactions/${unitIds.inMaadi}/edit`, api)
    expect([field(view, 'branch').exists(), field(view, 'department').exists()]).toEqual([false, false])
    expect([view.text('branch-kept'), view.text('department-kept')]).toEqual([expect.stringContaining('Cannot be shown'), expect.stringContaining('Cannot be shown')])
    await view.fill({ amount: '700' })
    await save(view)
    expect(api.calls('PATCH', `/transactions/${unitIds.inMaadi}`)[0]!.body).toEqual({ amount: egp(70_000) })
    expect([...api.calls('GET', '/branches'), ...api.calls('GET', '/departments')]).toEqual([])
  })
})

describe('the list', () => {
  it('has both as filters, in the address', async () => {
    const api = withUnits(new BranchesApi())
    const view = await openPage(`/en/app/transactions?branch=${unitIds.maadi}`, api)
    expect(view.rows()).toEqual([unitIds.inMaadi])
    await view.get('filters').get('select[name="department"]').setValue(unitIds.office)
    await vi.waitFor(() => expect(view.path()).toBe(`/en/app/transactions?branch=${unitIds.maadi}&department=${unitIds.office}`))
    await vi.waitFor(() => expect(view.asked()).toMatchObject({ 'filter[branch_id]': unitIds.maadi, 'filter[department_id]': unitIds.office }))
    expect(view.text('more-filters')).toBe('More filters (2)')
  })

  it('has no such filters where the features are off', async () => {
    const view = await openPage('/en/app/transactions', off())
    expect(view.wrapper.find('select[name="branch"], select[name="department"]').exists()).toBe(false)
  })
})
