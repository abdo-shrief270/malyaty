import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { isolateTests } from '../../../tests/support/nuxt'
import { closed, ids, office } from '../../branches/tests/fixtures/branches'
import { BranchesApi, branchesViewer, everyKey } from '../../branches/tests/support/branches-api'
import { wordsOf } from '../../budgets/tests/support/words'
import { loseAnswers, onFixtureDay, openPage, type Page } from '../../transactions/tests/support/view'

isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const row = (view: Page, id: string) => view.wrapper.get(`[data-department-id="${id}"]`)
const edit = (view: Page, id: string) => view.click(row(view, id).get('button').element)
const spending = (view: Page) => view.wrapper.findAll('[data-spending-id]').map((one) => [wordsOf(one), one.get('[data-testid="share"]').attributes('data-share')])
const save = (view: Page) => view.submit('department-form')
const parent = (view: Page) => view.dialog().get('select[name="parent"]')

describe('the page', () => {
  it('lists the departments with their parts, and what each spent with them', async () => {
    const view = await openPage('/en/app/departments', new BranchesApi())
    expect(view.wrapper.findAll('[data-department-id] p').map((name) => name.text())).toEqual(['Sales', 'Marketing', 'Warehouse', 'Office'])
    expect(spending(view)).toEqual([['Sales EGP 62,000', '100'], ['Marketing EGP 18,000', '29'], ['Warehouse EGP 34,000', '55'], ['Office EGP 20,000', '32']])
    expect(view.has('to-departments')).toBe(false)
  })

  it('says the rule when there are more parts, and what has no department', async () => {
    const api = new BranchesApi()
    api.departments = [...api.departments, { ...office, id: ids.closed, name: 'Cleaning', parent_id: ids.office }]
    api.spentWithout = 310_000
    const view = await openPage('/en/app/departments', api)
    expect(view.text('department-spending')).toContain('Each part stands under its department and is counted in it.')
    expect(spending(view).at(-1)).toEqual(['Without a department EGP 3,100', '5'])
  })

  it('has words for a month without spending, and for no department at all', async () => {
    const api = new BranchesApi()
    api.departments = []
    const view = await openPage('/en/app/departments', api)
    expect([view.text('empty-state'), view.text('department-spending')]).toEqual([expect.stringContaining('Add your departments'), expect.stringContaining('No spending in this month.')])
  })

  it('offers nothing to who may only look', async () => {
    const view = await openPage('/en/app/departments', branchesViewer())
    expect([view.has('add-department'), view.has('department-edit'), view.has('department-remove'), view.has('unit-restore')]).toEqual([false, false, false, false])
  })

  it('is not there without the right', async () => {
    const view = await openPage('/en/app/departments', new BranchesApi(everyKey.filter((key) => !key.startsWith('departments.'))))
    expect([view.has('no-access'), view.has('departments')]).toEqual([true, false])
  })

  it('tries each part again when it did not load', async () => {
    const api = new BranchesApi()
    let isDown = true
    const answer = api.handle.bind(api)
    api.handle = (method, url, ...rest) => (isDown && url.includes('/departments/summary') ? { status: 500, headers: {}, body: { error: { code: 'server_error', message: '', details: {} } } } : answer(method, url, ...rest))
    const view = await openPage('/en/app/departments', api)
    expect(view.has('departments')).toBe(true)
    isDown = false
    await view.retry()
    expect(spending(view)).toHaveLength(4)
  })
})

describe('adding and changing one', () => {
  it('adds a part of another one', async () => {
    const api = new BranchesApi()
    const view = await openPage('/en/app/departments', api)
    await view.press('add-department')
    await save(view)
    expect(view.dialog().text()).toContain('Write a name.')
    await view.dialog().get('[name="name"]').setValue('Events')
    // Two levels: a part has no parts.
    expect(parent(view).findAll('option').map((option) => option.text())).toEqual(['No other department', 'Sales', 'Warehouse', 'Office'])
    await parent(view).setValue(ids.sales)
    await save(view)
    expect(api.calls('POST', '/departments')[0]!.body).toEqual({ name: 'Events', parent_id: ids.sales })
    expect(view.wrapper.findAll('[data-department-id] p').map((name) => name.text())).toEqual(['Sales', 'Marketing', 'Events', 'Warehouse', 'Office'])
  })

  it('sends only what is different', async () => {
    const api = new BranchesApi()
    const view = await openPage('/en/app/departments', api)
    await edit(view, ids.marketing)
    await parent(view).setValue('')
    await save(view)
    expect(api.calls('PATCH', `/departments/${ids.marketing}`)[0]!.body).toEqual({ parent_id: null })
  })

  it('does not move one that has parts', async () => {
    const view = await openPage('/en/app/departments', new BranchesApi())
    await edit(view, ids.sales)
    expect(parent(view).attributes('disabled')).toBe('')
    expect(view.dialog().text()).toContain('It has parts of its own')
  })

  it('says that a new one may be there when no answer came', async () => {
    const view = await openPage('/en/app/departments', new BranchesApi())
    await view.press('add-department')
    await view.dialog().get('[name="name"]').setValue('Events')
    loseAnswers('POST', '/departments')
    await save(view)
    expect(view.text('department-unsure')).toContain('may be there already')
  })
})

describe('putting one away', () => {
  it('says why one with parts cannot be deleted, and archives it with them', async () => {
    const api = new BranchesApi()
    const view = await openPage('/en/app/departments', api)
    await edit(view, ids.sales)
    await view.inDialog('department-delete')
    await view.inDialog('confirm')
    expect(view.dialog().text()).toContain('This department has parts.')
    await view.inDialog('cancel')
    await edit(view, ids.sales)
    await view.inDialog('department-archive')
    await view.inDialog('confirm')
    expect(view.wrapper.findAll('[data-archived-id]').map((one) => one.get('p').text())).toEqual(['Sales', 'Marketing'])
    await view.click(view.wrapper.findAll('[data-archived-id] [data-testid="unit-restore"]')[1]!.element)
    expect(view.text('unit-archive')).toContain('Bring the department above it back first.')
  })

  it('does not offer to archive one with a part of somebody else, also when it cannot be deleted', async () => {
    const api = new BranchesApi()
    api.departments = api.departments.map((one) => (one.id === ids.office ? { ...one, can: { update: true, archive: false, delete: true } } : one))
    const view = await openPage('/en/app/departments', api)
    await edit(view, ids.office)
    expect(view.has('department-archive')).toBe(false)
    await view.inDialog('department-delete')
    await view.inDialog('confirm')
    expect(view.dialog().text()).not.toContain('You can archive it')
    expect(view.dialog().get('[data-testid="confirm"]').attributes('disabled')).toBe('')
  })

  it('deletes one that nothing belongs to', async () => {
    const api = new BranchesApi()
    api.departments = [...api.departments, closed]
    const view = await openPage('/en/app/departments', api)
    await view.press('unit-delete')
    await view.inDialog('confirm')
    expect(api.departments.some(({ id }) => id === ids.closed)).toBe(false)
  })
})
