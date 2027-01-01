import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests } from '../../../tests/support/nuxt'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import { wordsOf } from '../../budgets/tests/support/words'
import { go, loseAnswers, onFixtureDay, openPage, type Page } from '../../transactions/tests/support/view'
import { flowOf, ids, oldShop } from './fixtures/branches'
import { BranchesApi, branchesViewer, everyKey } from './support/branches-api'

isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const card = (view: Page, id: string) => view.wrapper.get(`[data-branch-id="${id}"]`)
const more = (view: Page, id: string) => view.click(card(view, id).get('[data-testid="branch-more"]').element)
const box = (view: Page, id: string) => view.dialog().get(`[name="account-${id}"]`)
const save = (view: Page) => view.submit('branch-form')

describe('the page', () => {
  it('shows what came in and went out in each branch, and its accounts', async () => {
    const view = await openPage('/en/app/branches', new BranchesApi())
    expect(view.wrapper.findAll('[data-branch-id] h2').map((title) => title.text())).toEqual(['Maadi', 'Nasr City'])
    expect(wordsOf(card(view, ids.maadi))).toBe('Maadi In EGP +84,000 Out EGP 61,000 Difference EGP 23,000 Accounts: Pocket and Salary')
    expect(view.has('without-branch')).toBe(false)
    expect(view.text('department-spending')).toContain('Marketing is a part of Sales')
    expect(view.get('to-departments').attributes('href')).toBe('/en/app/departments')
  })

  it('has the month in its address, and none that has not come', async () => {
    const api = new BranchesApi()
    const view = await openPage('/en/app/branches', api)
    const asked = () => [api.calls('GET', '/branches/summary'), api.calls('GET', '/departments/summary')].map((calls) => calls.at(-1)!.query.get('from'))
    expect([view.text('month'), ...asked()]).toEqual(['December 2026', '2026-12-01', '2026-12-01'])
    expect([view.get('month-before').attributes('href'), view.has('month-after')]).toEqual(['/en/app/branches?month=2026-11', false])
    await go('/en/app/branches?month=2026-11')
    await vi.waitFor(() => expect(asked()).toEqual(['2026-11-01', '2026-11-01']))
    expect([view.text('month'), view.get('month-after').attributes('href')]).toEqual(['November 2026', '/en/app/branches'])
  })

  it('says what has no branch, so that the numbers add up', async () => {
    const api = new BranchesApi()
    api.withoutBranch = flowOf(0, 120_000)
    expect(wordsOf((await openPage('/en/app/branches', api)).get('without-branch'))).toBe('Without a branch: In EGP 0 Out EGP 1,200')
  })

  it('leaves out the departments while that feature is off', async () => {
    const api = new BranchesApi(everyKey.filter((key) => !key.startsWith('departments.')))
    const view = await openPage('/en/app/branches', api)
    expect([view.has('department-spending'), api.calls('GET', '/departments/summary').length]).toEqual([false, 0])
  })

  it('shows no amounts to who may not see them', async () => {
    const api = new BranchesApi(everyKey.filter((key) => !key.startsWith('transactions.')))
    const view = await openPage('/en/app/branches', api)
    expect(wordsOf(card(view, ids.maadi))).toBe('Maadi Accounts: Pocket and Salary')
    expect([view.has('month-nav'), view.has('department-spending'), api.calls('GET', '/branches/summary').length]).toEqual([false, false, 0])
  })

  it('offers nothing to who may only look', async () => {
    const view = await openPage('/en/app/branches', branchesViewer())
    expect([view.has('add-branch'), view.has('branch-more'), view.has('unit-restore'), view.has('unit-delete')]).toEqual([false, false, false, false])
  })

  it('has words for no branch at all', async () => {
    const api = branchesViewer()
    api.branches = []
    expect((await openPage('/en/app/branches', api)).text('empty-state')).toContain('There are no branches yet.')
  })

  it('is not there without the right', async () => {
    const view = await openPage('/en/app/branches', new BranchesApi(everyKey.filter((key) => !key.startsWith('branches.'))))
    expect([view.has('no-access'), view.has('branches')]).toEqual([true, false])
  })

  it('tries again when it did not load', async () => {
    const api = new BranchesApi()
    let isDown = true
    const answer = api.handle.bind(api)
    api.handle = (method, url, ...rest) => (isDown && url.includes('/branches') ? { status: 500, headers: {}, body: { error: { code: 'server_error', message: '', details: {} } } } : answer(method, url, ...rest))
    const view = await openPage('/en/app/branches', api)
    expect(view.has('branches')).toBe(false)
    isDown = false
    await view.retry()
    expect(view.has('branches')).toBe(true)
  })
})

describe('adding and changing one', () => {
  it('adds a branch with its accounts', async () => {
    const api = new BranchesApi()
    api.branches = []
    const view = await openPage('/en/app/branches', api)
    await view.click(view.get('empty-state').get('button').element)
    await save(view)
    expect(view.dialog().text()).toContain('Write a name.')
    await view.dialog().get('[name="name"]').setValue(' Giza ')
    await box(view, accountIds.cash).setValue(true)
    await save(view)
    expect(api.calls('POST', '/branches')[0]!.body).toEqual({ name: 'Giza', code: null })
    expect(api.branches).toMatchObject([{ name: 'Giza', accounts: [{ id: accountIds.cash }] }])
    expect(view.toasts()).toContain('Giza was added.')
    expect(view.text('branches')).toContain('Accounts: Pocket')
  })

  it('sends only what is different, and says where an account is now', async () => {
    const api = new BranchesApi()
    const view = await openPage('/en/app/branches', api)
    await more(view, ids.maadi)
    expect(view.dialog().text()).toContain('Now in Nasr City')
    expect(view.dialog().text()).not.toContain('Old bank')
    await view.dialog().get('[name="name"]').setValue('Old Maadi')
    await save(view)
    expect([api.calls('PATCH', `/branches/${ids.maadi}`).map(({ body }) => body), api.calls('PUT', `/branches/${ids.maadi}/accounts`)]).toEqual([[{ name: 'Old Maadi' }], []])

    await more(view, ids.maadi)
    await box(view, accountIds.wallet).setValue(true)
    await save(view)
    expect(api.calls('PATCH', `/branches/${ids.maadi}`)).toHaveLength(1)
    expect([wordsOf(card(view, ids.maadi)), wordsOf(card(view, ids.nasr))]).toEqual([expect.stringContaining('Pocket, Salary, and Phone'), expect.not.stringContaining('Accounts')])
  })

  it('cannot take an account the member may not change', async () => {
    const api = new BranchesApi()
    api.accounts = api.accounts.map((account) => (account.id === accountIds.wallet ? { ...account, can: { ...account.can, update: false } } : account))
    const view = await openPage('/en/app/branches', api)
    await more(view, ids.maadi)
    expect([box(view, accountIds.wallet).attributes('disabled'), box(view, accountIds.cash).attributes('disabled')]).toEqual(['', undefined])
  })

  it('shows what the API refuses next to it', async () => {
    const view = await openPage('/en/app/branches', new BranchesApi())
    await more(view, ids.nasr)
    await view.dialog().get('[name="code"]').setValue('MD')
    await save(view)
    expect(view.dialog().text()).toContain('Another branch has this code already.')
  })

  it('goes on with the accounts when only those did not arrive', async () => {
    const api = new BranchesApi()
    const view = await openPage('/en/app/branches', api)
    await view.press('add-branch')
    await view.dialog().get('[name="name"]').setValue('Giza')
    await box(view, accountIds.cash).setValue(true)
    const off = api.on('PUT', '/branches/*/accounts', fail(422, 'validation_failed', { fields: { 'account_ids.0': ['This account does not exist.'] } }))
    await save(view)
    expect(view.dialog().text()).toContain('This account does not exist.')
    void off
    await box(view, accountIds.cash).setValue(false)
    await save(view)
    expect(api.calls('POST', '/branches')).toHaveLength(1)
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
  })

  it('says that a new one may be there when no answer came', async () => {
    const view = await openPage('/en/app/branches', new BranchesApi())
    await view.press('add-branch')
    await view.dialog().get('[name="name"]').setValue('Giza')
    loseAnswers('POST', '/branches')
    await save(view)
    expect(view.text('branch-unsure')).toContain('may be there already')
    await vi.waitFor(() => expect(view.text('branches')).toContain('Giza'))
  })
})

describe('putting one away', () => {
  it('archives one instead of deleting what is in use, and brings it back', async () => {
    const api = new BranchesApi()
    const view = await openPage('/en/app/branches', api)
    await more(view, ids.maadi)
    await view.inDialog('branch-delete')
    expect(view.dialog().text()).toContain('Delete Maadi?')
    await view.inDialog('confirm')
    expect(view.dialog().text()).toContain('Maadi is in use')
    await view.inDialog('confirm')
    expect(api.branches[0]).toMatchObject({ is_archived: true })
    expect(view.toasts()).toContain('Maadi was archived.')
    expect(view.text('unit-archive')).toContain('Maadi')
    await view.press('unit-restore')
    expect(view.has('unit-archive')).toBe(false)
    expect(card(view, ids.maadi).exists()).toBe(true)
  })

  it('deletes one that nothing belongs to', async () => {
    const api = new BranchesApi()
    api.branches = [...api.branches, oldShop]
    const view = await openPage('/en/app/branches', api)
    await view.press('unit-delete')
    await view.inDialog('confirm')
    expect(api.branches.map(({ id }) => id)).toEqual([ids.maadi, ids.nasr])
    expect(view.toasts()).toContain('The old shop was deleted.')
  })
})
