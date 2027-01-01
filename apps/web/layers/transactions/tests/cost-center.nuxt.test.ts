import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests } from '../../../tests/support/nuxt'
import { home, ids as assetIds } from '../../cost_centers/tests/fixtures/cost-centers'
import { CostCentersApi, withoutCostCenters } from '../../cost_centers/tests/support/cost-centers-api'
import { ids as projectIds } from '../../projects/tests/fixtures/projects'
import { ids } from './fixtures/transactions'
import { onFixtureDay, openPage, type Page } from './support/view'

// The optional field `transaction.cost_center`: on expenses where the capabilities have it, seen everywhere else.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const picker = (view: Page) => view.wrapper.find('[data-testid="transaction-form"] select[name="cost_center"]')
const chosen = (view: Page) => (picker(view).element as HTMLSelectElement).value
const save = (view: Page) => view.submit('transaction-form')
const sentLines = (api: CostCentersApi) => (api.calls('POST', '/transactions')[0]!.body as { lines: { cost_center_id?: string }[] }).lines

describe('recording for a car', () => {
  it('starts with the one in the address, and sends it with the part', async () => {
    const api = new CostCentersApi()
    const view = await openPage(`/en/app/transactions/new?type=expense&cost_center=${assetIds.car}`, api)
    expect(chosen(view)).toBe(assetIds.car)
    await view.fill({ amount: '600' })
    await save(view)
    expect(sentLines(api)).toMatchObject([{ cost_center_id: assetIds.car }])
  })

  it('takes one that is chosen, for all the parts, also one that is added later', async () => {
    const api = new CostCentersApi()
    const view = await openPage('/en/app/transactions/new?type=expense', api)
    await picker(view).setValue(assetIds.car)
    await view.fill({ amount: '30' })
    await view.press('split-start')
    for (const [at, field] of view.wrapper.findAll('[data-testid="split-line"] [data-testid="money-input"]').entries()) await field.setValue(at ? '20' : '10')
    await save(view)
    expect(sentLines(api).map((line) => line.cost_center_id)).toEqual([assetIds.car, assetIds.car])
  })

  it('says nothing about one nobody chose', async () => {
    const api = new CostCentersApi()
    const view = await openPage('/en/app/transactions/new', api)
    await view.fill({ amount: '600' })
    await save(view)
    expect(sentLines(api)[0]).not.toHaveProperty('cost_center_id')
  })

  it.each(['income', 'transfer'])('has none on %s, where there is none to send either', async (type) => {
    const view = await openPage(`/en/app/transactions/new?type=${type}&cost_center=${assetIds.car}`, new CostCentersApi())
    expect(picker(view).exists()).toBe(false)
  })

  it('does not offer what is archived', async () => {
    const api = new CostCentersApi().withMore()
    const view = await openPage('/en/app/transactions/new?type=expense', api)
    expect(picker(view).findAll('option').map((option) => (option.element as HTMLOptionElement).value)).not.toContain(assetIds.oldCar)
    expect(api.calls('GET', '/cost-centers')[0]!.query.get('filter[is_archived]')).toBe('false')
  })

  it('shows what the API refuses next to it', async () => {
    const api = new CostCentersApi()
    api.on('POST', '/transactions', fail(422, 'validation_failed', { fields: { 'lines.0.cost_center_id': ['This takes no new records.'] } }))
    const view = await openPage(`/en/app/transactions/new?type=expense&cost_center=${assetIds.car}`, api)
    await view.fill({ amount: '600' })
    await save(view)
    expect(view.text('more')).toContain('This takes no new records.')
  })
})

describe('a record that has one', () => {
  it('gives it up when it is cleared', async () => {
    const api = new CostCentersApi()
    const view = await openPage(`/en/app/transactions/${assetIds.repairs}/edit`, api)
    expect(chosen(view)).toBe(assetIds.car)
    await picker(view).setValue('')
    await save(view)
    expect(api.calls('PATCH', `/transactions/${assetIds.repairs}`)[0]!.body).toMatchObject({ lines: [{ cost_center_id: null }] })
  })

  it('shows it and nothing to choose where the field is off', async () => {
    const api = withoutCostCenters()
    const view = await openPage(`/en/app/transactions/${assetIds.repairs}/edit`, api)
    expect(picker(view).exists()).toBe(false)
    expect(view.text('cost-center-kept')).toContain('Cannot be shown')
    await view.fill({ amount: '1900' })
    await save(view)
    expect(api.calls('PATCH', `/transactions/${assetIds.repairs}`)[0]!.body).toEqual({ amount: { amount: 190_000, currency: 'EGP' } })
    expect(api.calls('GET', '/cost-centers')).toHaveLength(0)
  })

  it('leads to it from its page, beside its project', async () => {
    const api = new CostCentersApi()
    api.transactions = api.transactions.map((item) => (item.id === assetIds.repairs ? { ...item, lines: item.lines.map((line) => ({ ...line, project_id: projectIds.website })) } : item))
    const view = await openPage(`/en/app/transactions/${assetIds.repairs}`, api)
    expect(view.get('cost-center').get('a').attributes('href')).toBe(`/en/app/assets/${assetIds.car}`)
    expect(view.get('project').get('a').attributes('href')).toBe(`/en/app/projects/${projectIds.website}`)
  })

  it('is not named where there is none', async () => {
    expect((await openPage(`/en/app/transactions/${ids.lunch}`, new CostCentersApi())).has('cost-center')).toBe(false)
  })
})

describe('the list', () => {
  it('has the one of the address as a filter, and can be cleared', async () => {
    const api = new CostCentersApi()
    const view = await openPage(`/en/app/transactions?cost_center=${assetIds.car}`, api)
    expect(view.asked()).toMatchObject({ 'filter[cost_center_id]': assetIds.car })
    expect(view.rows()).toEqual([assetIds.fuelMoney, assetIds.repairs, assetIds.fuelBefore])
    expect((view.get('filters').get('select[name="cost_center"]').element as HTMLSelectElement).value).toBe(assetIds.car)
    await view.press('clear-filters')
    expect(view.path()).toBe('/en/app/transactions')
  })

  it('keeps one that is chosen in the address', async () => {
    const api = new CostCentersApi()
    api.costCenters = [...api.costCenters, home]
    const view = await openPage('/en/app/transactions', api)
    await view.get('filters').get('select[name="cost_center"]').setValue(home.id)
    await vi.waitFor(() => expect(view.path()).toBe(`/en/app/transactions?cost_center=${home.id}`))
  })

  it('has no such filter where the module is off', async () => {
    const view = await openPage('/en/app/transactions', withoutCostCenters())
    expect(view.wrapper.find('select[name="cost_center"]').exists()).toBe(false)
  })
})
