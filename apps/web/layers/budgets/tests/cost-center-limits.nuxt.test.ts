import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { isolateTests } from '../../../tests/support/nuxt'
import { home, ids as assetIds } from '../../cost_centers/tests/fixtures/cost-centers'
import { CostCentersApi, withoutCostCenters } from '../../cost_centers/tests/support/cost-centers-api'
import { onFixtureDay, openPage, type Page } from '../../transactions/tests/support/view'
import * as data from './fixtures/budgets'
import { wordsOf } from './support/words'

// The limits for cars and other things, beside those for projects.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const PATH = '/en/app/budgets'
const LIMIT = '01jbud00000000000000000090'
const carLimit = data.projectLimit(LIMIT, assetIds.car, 250_000, { scope_type: 'cost_center' })
function withLimit(api = new CostCentersApi()): CostCentersApi {
  api.projectLimits = [data.projectLimits[0]!, carLimit]
  api.projectSpent = { ...api.projectSpent, [assetIds.car]: 300_000 }
  return api
}
const row = (view: Page) => wordsOf(view.wrapper.get(`[data-budget-id="${LIMIT}"]`))

describe('limits for cars and other things', () => {
  it('stand apart from those for projects, with their names and where it went', async () => {
    const view = await openPage(PATH, withLimit())
    expect(row(view)).toBe('Car EGP 500 over Spent EGP 3,000 of EGP 2,500 Every month')
    expect(wordsOf(view.get('project-limits'))).not.toContain('EGP 500 over')
    const spent = new URL(view.wrapper.get(`[data-budget-id="${LIMIT}"] a`).attributes('href')!, 'http://x')
    expect(Object.fromEntries(spent.searchParams)).toMatchObject({ cost_center: assetIds.car, from: '2026-12-01', to: '2026-12-31' })
  })

  it('are set by month, for what somebody has', async () => {
    const api = new CostCentersApi()
    api.costCenters = [home, ...api.costCenters]
    const view = await openPage(PATH, api)
    expect(view.has('cost-center-limits-empty')).toBe(true)
    await view.press('add-cost-center-limit')
    await view.submit('cost-center-limit-form')
    expect(wordsOf(view.dialog())).toContain('Choose what the limit is for.')
    await view.dialog().get('select[name="cost_center"]').setValue(home.id)
    await view.fill({ amount: '1500' })
    await view.submit('cost-center-limit-form')
    expect(api.calls('POST', '/budgets')[0]!.body).toMatchObject({ scope_type: 'cost_center', scope_id: home.id, period: 'monthly', amount: data.egp(150_000) })
    expect(wordsOf(view.get('cost-center-limits'))).toContain('Flat in Nasr City')
  })

  it('change, and go with a question', async () => {
    const api = withLimit()
    const view = await openPage(PATH, api)
    await view.press('cost-center-limit-open')
    await view.fill({ amount: '4000' })
    await view.submit('cost-center-limit-form')
    expect(api.calls('PATCH', `/budgets/${LIMIT}`)[0]!.body).toEqual({ amount: data.egp(400_000) })
    await view.press('cost-center-limit-open')
    await view.press('cost-center-limit-delete')
    await view.inDialog('confirm')
    expect(api.calls('DELETE', `/budgets/${LIMIT}`)).toHaveLength(1)
    expect(view.has('cost-center-limits-empty')).toBe(true)
  })

  it('are not there, and nothing is asked, where the module is off', async () => {
    const api = withLimit(withoutCostCenters())
    const view = await openPage(PATH, api)
    expect([view.has('project-limits'), view.has('cost-center-limits')]).toEqual([true, false])
    expect(api.calls('GET', '/cost-centers')).toHaveLength(0)
  })

  it('have their name in the widget', async () => {
    const view = await openPage('/en/app', withLimit())
    expect(wordsOf(view.get('budgets-widget'))).toMatch(/Car ?EGP 500 over/)
  })
})
