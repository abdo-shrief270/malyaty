import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests } from '../../../tests/support/nuxt'
import { ids as projectIds } from '../../projects/tests/fixtures/projects'
import { everyKey, ProjectsApi } from '../../projects/tests/support/projects-api'
import * as shell from '../../../tests/fixtures/data'
import { ids } from './fixtures/transactions'
import { onFixtureDay, openPage, type Page } from './support/view'

// The optional field `transaction.project`: on expense and income where the capabilities have it, seen everywhere else.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const picker = (view: Page) => view.wrapper.find('[data-testid="transaction-form"] [data-testid="project-picker"]')
const nameIn = (view: Page) => (picker(view).element as HTMLInputElement).value
const save = (view: Page) => view.submit('transaction-form')
/** The module is off: neither its field nor its rights are there. */
function withoutProjects(): ProjectsApi {
  const api = new ProjectsApi()
  const before = api.capabilities[shell.ids.personal]!
  api.capabilities[shell.ids.personal] = { ...before, fields: {}, permissions: everyKey.filter((key) => !key.startsWith('projects.')) }
  return api
}

describe('recording for a project', () => {
  it('starts with the one in the address, and sends it with the part', async () => {
    const api = new ProjectsApi()
    const view = await openPage(`/en/app/transactions/new?type=expense&project=${projectIds.website}`, api)
    expect(nameIn(view)).toBe('Website redesign')
    await view.fill({ amount: '600' })
    await save(view)
    expect(api.calls('POST', '/transactions')[0]!.body).toMatchObject({ type: 'expense', lines: [{ project_id: projectIds.website }] })
  })

  it('takes one that is chosen, for all the parts, also one that is added later', async () => {
    const api = new ProjectsApi()
    const view = await openPage('/en/app/transactions/new?type=expense', api)
    await view.pick(picker(view).element, 'menu', true)
    expect(nameIn(view)).toBe('Menu app')
    await view.fill({ amount: '30' })
    await view.press('split-start')
    for (const [at, field] of view.wrapper.findAll('[data-testid="split-line"] [data-testid="money-input"]').entries()) await field.setValue(at ? '20' : '10')
    await save(view)
    expect((api.calls('POST', '/transactions')[0]!.body as { lines: { project_id: string }[] }).lines.map((line) => line.project_id)).toEqual([projectIds.menu, projectIds.menu])
  })

  it('says nothing about a project nobody chose', async () => {
    const api = new ProjectsApi()
    const view = await openPage('/en/app/transactions/new', api)
    await view.fill({ amount: '600' })
    await save(view)
    expect((api.calls('POST', '/transactions')[0]!.body as { lines: object[] }).lines[0]).not.toHaveProperty('project_id')
  })

  it('has none on a transfer', async () => {
    const view = await openPage('/en/app/transactions/new?type=transfer', new ProjectsApi())
    expect(picker(view).exists()).toBe(false)
  })

  it('shows what the API refuses next to it', async () => {
    const api = new ProjectsApi()
    api.on('POST', '/transactions', fail(422, 'validation_failed', { fields: { 'lines.0.project_id': ['This project does not exist.'] } }))
    const view = await openPage(`/en/app/transactions/new?project=${projectIds.website}`, api)
    await view.fill({ amount: '600' })
    await save(view)
    expect(view.text('more')).toContain('This project does not exist.')
  })
})

describe('a record that has one', () => {
  it('keeps it out of a change of something else, and gives it up when it is cleared', async () => {
    const api = new ProjectsApi()
    const view = await openPage(`/en/app/transactions/${projectIds.hosting}/edit`, api)
    expect(nameIn(view)).toBe('Website redesign')
    await view.press('project-clear')
    await save(view)
    expect(api.calls('PATCH', `/transactions/${projectIds.hosting}`)[0]!.body).toMatchObject({ lines: [{ project_id: null }] })
  })

  it('shows it and nothing to choose where the field is off', async () => {
    const api = withoutProjects()
    const view = await openPage(`/en/app/transactions/${projectIds.hosting}/edit`, api)
    expect(picker(view).exists()).toBe(false)
    expect(view.text('project-kept')).toContain('Cannot be shown')
    expect(api.calls('GET', `/projects/${projectIds.website}`)).toHaveLength(0)
    await view.fill({ amount: '1900' })
    await save(view)
    expect(api.calls('PATCH', `/transactions/${projectIds.hosting}`)[0]!.body).toEqual({ amount: { amount: 190_000, currency: 'EGP' } })
  })

  it('leads to it from its page', async () => {
    const view = await openPage(`/en/app/transactions/${projectIds.hosting}`, new ProjectsApi())
    expect(view.get('project').get('a').attributes('href')).toBe(`/en/app/projects/${projectIds.website}`)
  })

  it('is not named where there is none', async () => {
    const view = await openPage(`/en/app/transactions/${ids.lunch}`, new ProjectsApi())
    expect(view.has('project')).toBe(false)
  })
})

describe('the list', () => {
  it('has the project of the address as a filter with its name, and can be cleared', async () => {
    const api = new ProjectsApi()
    const view = await openPage(`/en/app/transactions?project=${projectIds.website}`, api)
    expect(view.asked()).toMatchObject({ 'filter[project_id]': projectIds.website })
    expect(view.rows()).toEqual([projectIds.hosting, projectIds.fonts])
    expect((view.get('filters').get('[data-testid="project-picker"]').element as HTMLInputElement).value).toBe('Website redesign')
    await view.press('clear-filters')
    expect(view.path()).toBe('/en/app/transactions')
    expect(view.rows().length).toBeGreaterThan(2)
  })
})
