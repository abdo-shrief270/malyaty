import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { arrive, holdAnswers, leave, loseAnswers, onFixtureDay, openPage, toShop, type Page } from '../../transactions/tests/support/view'
import * as data from './fixtures/projects'
import { everyKey, projectViewer, ProjectsApi } from './support/projects-api'

// Projects: the list, one of them with its stages, the form, and the widget of the home page.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids, egp } = data
const bare = (text: string) => text.replace(/[\u2066-\u2069]/g, '').replace(/\u00a0/g, ' ').replace(/\s+/g, ' ')
const card = (view: Page, id: string) => bare(view.wrapper.get(`[data-project-id="${id}"]`).text())
const shownIds = (view: Page) => view.wrapper.findAll('[data-project-id]').map((item) => item.attributes('data-project-id'))
const stage = (view: Page, id: string) => view.wrapper.get(`[data-milestone-id="${id}"]`)
const inStage = (view: Page, id: string, testId: string) => view.click(stage(view, id).get(`[data-testid="${testId}"]`).element)
const chip = (view: Page, key: string) => view.click(view.wrapper.get(`[data-chip="${key}"]`).element)
const page = `/en/app/projects/${ids.website}`
const stages = `/projects/${ids.website}/milestones`

describe('the list', () => {
  it('has the work under way, with what came in, what is waiting and the hours', async () => {
    const view = await openPage('/en/app/projects', new ProjectsApi())
    expect(shownIds(view)).toEqual([ids.website, ids.menu, ids.brand])
    expect(card(view, ids.website)).toMatch(/Delta Marketing · fixed price.*15,000.*Received.*of EGP 45,000.*EGP 20,000 waiting.*38 h worked/)
    expect(card(view, ids.menu)).toMatch(/by the hour.*8,000.*Paid by the hour, EGP 400.*EGP 10,000 waiting/)
    expect(card(view, ids.brand)).toContain('EGP 12,000 late')
  })

  it('has the others behind a chip that stays in the address', async () => {
    const api = new ProjectsApi()
    const view = await openPage('/en/app/projects', api)
    await chip(view, 'lead')
    expect(view.path()).toBe('/en/app/projects?show=lead')
    expect(shownIds(view)).toEqual([ids.book])
    await chip(view, 'done')
    expect(card(view, ids.old)).toContain('Cancelled')
    expect(api.calls('GET', '/projects').at(-1)!.query.get('filter[status]')).toBe('done,cancelled')
    await chip(view, 'active')
    expect(view.path()).toBe('/en/app/projects')
  })

  it('reads in Arabic', async () => {
    const view = await openPage('/app/projects', new ProjectsApi())
    expect(card(view, ids.website)).toMatch(/سعر ثابت.*استلمت.*من 45,000 ج\.م.*20,000 ج\.م بانتظار الدفع.*38 س عمل/)
  })

  it('leads to the first one', async () => {
    const api = new ProjectsApi()
    api.projects = []
    const view = await openPage('/en/app/projects', api)
    expect(view.get('empty-state').get('a').attributes('href')).toBe('/en/app/projects/new')
  })

  it('has no hours where time is not to be seen, and nothing to add for a viewer', async () => {
    const api = projectViewer()
    api.projects = api.projects.map((project) => ({ ...project, minutes: null }))
    const view = await openPage('/en/app/projects', api)
    expect(view.has('project-hours')).toBe(false)
    expect(view.has('add-project')).toBe(false)
  })

  it('asks for nothing where the module is off', async () => {
    const api = new ProjectsApi(everyKey.filter((key) => !key.startsWith('projects.')))
    const view = await openPage('/en/app/projects', api)
    expect(view.wrapper.text()).toContain('does not include this page')
    expect(api.calls('GET', '/projects')).toHaveLength(0)
  })

  it('can be tried again', async () => {
    const api = new ProjectsApi()
    api.on('GET', '/projects', fail(503, 'server_error'))
    const view = await openPage('/en/app/projects', api)
    api.on('GET', '/projects', { body: { data: data.projects.slice(0, 1).map(data.summaryOf), meta: { next_cursor: null } } })
    await view.retry()
    expect(shownIds(view)).toEqual([ids.website])
  })

  it('shows nothing of one workspace in the next, also when an answer comes late', async () => {
    const api = new ProjectsApi()
    const view = await openPage('/en/app/projects', api)
    const held = holdAnswers('GET', '/projects')
    await chip(view, 'all')
    held.stop()
    api.projects = []
    await toShop()
    await held.release()
    expect(shownIds(view)).toEqual([])
  })
})

describe('one project', () => {
  it('says what it earned, and what each hour came to', async () => {
    const view = await openPage(page, new ProjectsApi())
    expect(bare(view.text('earned'))).toBe('EGP12,600')
    expect(bare(view.text('earned-about'))).toBe('about EGP 332 for each of 38 hours, after what you spent')
    expect(bare(view.text('project-tiles'))).toMatch(/Received.*\+15,000.*Spent on it.*2,400.*Waiting to be paid.*20,000.*Still to come.*15,000/)
    expect(bare(view.text('project-spending'))).toMatch(/Hosting for a year.*12 Dec 2026.*1,800.*Fonts.*600/)
  })

  it('leads to a new invoice, new time and a new expense of this project', async () => {
    const view = await openPage(page, new ProjectsApi([...everyKey, 'invoicing.create', 'time_tracking.create']))
    const to = (testId: string) => view.get(testId).attributes('href')
    expect(to('project-invoice')).toContain(`/app/invoices/new?project=${ids.website}`)
    expect(to('project-add-time')).toContain(`/app/time?project=${ids.website}`)
    expect(to('add-spending')).toBe(`/en/app/transactions/new?type=expense&project=${ids.website}`)
  })

  it('works without the other modules, and asks them nothing', async () => {
    const api = new ProjectsApi(data.projectKeys)
    const view = await openPage(page, api)
    for (const gone of ['project-invoice', 'project-add-time', 'project-time', 'project-spending', 'earned']) expect(view.has(gone)).toBe(false)
    expect(view.has('stages')).toBe(true)
    for (const path of ['/time-entries', '/transactions', `/projects/${ids.website}/profitability`]) expect(api.calls('GET', path)).toHaveLength(0)
  })

  it('says the minutes too when it was little time', async () => {
    const api = new ProjectsApi()
    api.profitability = data.profitability({ expenses: egp(0), effective_hourly_rate: egp(153_846), minutes: { worked: 390, billable: 0 } })
    const view = await openPage(page, api)
    expect(bare(view.text('earned-about'))).toBe('about EGP 1,538 an hour, for 6 h 30 min')
  })

  it('says when it cost more than it brought in', async () => {
    const api = new ProjectsApi()
    api.profitability = data.profitability({ income: egp(0), profit: egp(-240_000), effective_hourly_rate: egp(-6_300) })
    const view = await openPage(page, api)
    expect(view.get('project').text()).toContain('It cost you more than it brought in')
    expect(view.text('earned-about')).toBe('after what you spent')
  })

  it('shows a viewer the same, with nothing to change', async () => {
    const view = await openPage(page, projectViewer())
    expect(view.has('earned')).toBe(true)
    for (const gone of ['project-edit', 'add-stage', 'stage-open', 'stage-done']) expect(view.has(gone)).toBe(false)
  })

  it('says when it is gone', async () => {
    const view = await openPage('/en/app/projects/01jprj00000000000000000099', new ProjectsApi())
    expect(view.has('gone')).toBe(true)
  })
})

describe('its stages', () => {
  it('say where each one is, with its invoice', async () => {
    const view = await openPage(page, new ProjectsApi())
    expect(bare(stage(view, ids.design).text())).toMatch(/Design agreed.*10 Dec 2026.*15,000.*Paid/)
    expect(bare(stage(view, ids.second).text())).toMatch(/INV-0012 · due 14 Jan 2027.*Invoiced/)
    expect(stage(view, ids.second).get('[data-testid="stage-invoice"]').attributes('href')).toContain(`/app/invoices/${ids.invoice}`)
    expect(bare(stage(view, ids.launch).text())).toContain('planned for 1 Feb 2027')
  })

  it('asks for the money of one that is done, and takes that back', async () => {
    const api = new ProjectsApi()
    const view = await openPage(page, api)
    await inStage(view, ids.launch, 'stage-done')
    expect(bare(view.toasts())).toContain('Delta Marketing owes you EGP 15,000 for it now.')
    expect(bare(stage(view, ids.launch).text())).toContain('Waiting to be paid')
    // The button that was used is gone; the focus is still in its row.
    expect(document.activeElement?.closest('[data-milestone-id]')?.getAttribute('data-milestone-id')).toBe(ids.launch)
    await inStage(view, ids.launch, 'stage-undo')
    expect(bare(stage(view, ids.launch).text())).toContain('It is done')
    expect(api.calls('POST', `${stages}/${ids.launch}/due`)[0]!.headers['idempotency-key']).toBeTruthy()
  })

  it('shows one that was done after all, when no answer came', async () => {
    const view = await openPage(page, new ProjectsApi())
    loseAnswers('POST', `${stages}/${ids.launch}/due`)
    await inStage(view, ids.launch, 'stage-done')
    expect(bare(view.toasts())).toContain('owes you')
    expect(stage(view, ids.launch).find('[data-testid="stage-undo"]').exists()).toBe(true)
  })

  it('says why one cannot be taken back, and shows it as it is now', async () => {
    const api = new ProjectsApi()
    const view = await openPage(page, api)
    await inStage(view, ids.launch, 'stage-done')
    api.projects = api.projects.map((project) => ({ ...project, milestones: project.milestones.map((item) => (item.id === ids.launch ? { ...item, paid: egp(100_000), can: data.nothing } : item)) }))
    await inStage(view, ids.launch, 'stage-undo')
    expect(view.toasts()).toContain('Something was paid')
    expect(bare(stage(view, ids.launch).text())).toContain('EGP 1,000 paid')
    expect(stage(view, ids.launch).find('[data-testid="stage-undo"]').exists()).toBe(false)
  })

  it('takes a new one', async () => {
    const api = new ProjectsApi()
    const view = await openPage(page, api)
    await view.press('add-stage')
    await view.submit('stage-form')
    expect(view.dialog().findAll('[aria-invalid="true"]')).toHaveLength(2)
    await view.fill({ title: 'A year of care', amount: '2500.5', day: '2027-03-01' })
    await view.submit('stage-form')
    expect(api.calls('POST', stages)[0]!.body).toEqual({ title: 'A year of care', amount: egp(250_050), due_on: '2027-03-01' })
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(view.text('stages')).toContain('A year of care')
    expect(bare(view.text('project-tiles'))).toContain('17,500.50')
  })

  it('says that a new one may be there when no answer came, and shows it behind', async () => {
    const view = await openPage(page, new ProjectsApi())
    await view.press('add-stage')
    await view.fill({ title: 'Twice?', amount: '10' })
    loseAnswers('POST', stages)
    await view.submit('stage-form')
    expect(view.text('stage-unsure')).toContain('may have been added')
    expect(view.text('stages')).toContain('Twice?')
  })

  it('changes only what is different, and asks before typed text goes away', async () => {
    const api = new ProjectsApi()
    const view = await openPage(page, api)
    await inStage(view, ids.launch, 'stage-open')
    await view.fill({ amount: '16000' })
    await view.dialog().trigger('cancel')
    await settle()
    expect(view.text('unsaved')).toContain('not saved')
    await view.click(view.get('unsaved').get('[data-testid="cancel"]').element)
    await view.submit('stage-form')
    expect(api.calls('PATCH', `${stages}/${ids.launch}`)[0]!.body).toEqual({ amount: egp(1_600_000) })
  })

  it.each([['/en', 'is on a draft invoice, so its amount stays'], ['', 'في مسودة فاتورة، فيبقى مبلغها كما هو']])('keeps its amount while a draft invoice has it ("%s")', async (prefix, words) => {
    const api = new ProjectsApi()
    const view = await openPage(page.replace('/en', prefix), api)
    await inStage(view, ids.launch, 'stage-open')
    // It went on a draft while the dialog was open.
    api.projects = api.projects.map((project) => ({ ...project, milestones: project.milestones.map((stage) => (stage.id === ids.launch ? { ...stage, invoice: { id: '01jinv00000000000000000013', number: null, status: 'draft' as const, due_on: null } } : stage)) }))
    await view.fill({ amount: '16000' })
    await view.submit('stage-form')
    expect(view.dialog().text()).toContain(words)
    expect(view.field('amount')).toBe('16000')
    await view.fill({ amount: '15000', title: 'Go live' })
    await view.submit('stage-form')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
  })

  it('goes away after a question', async () => {
    const api = new ProjectsApi()
    const view = await openPage(page, api)
    await inStage(view, ids.launch, 'stage-open')
    await view.inDialog('stage-delete')
    expect(bare(view.dialog().text())).toContain('Delete the stage "Launch"?')
    await view.inDialog('confirm')
    expect(view.wrapper.find(`[data-milestone-id="${ids.launch}"]`).exists()).toBe(false)
    expect(document.activeElement?.getAttribute('data-testid')).toBe('add-stage')
  })
})

describe('the form', () => {
  const open = (api: ProjectsApi, path = '/en/app/projects/new') => openPage(path, api)
  const client = (view: Page, name: string) => view.pick(view.get('contact-picker').element, name, true)

  it('starts a project for a price', async () => {
    const api = new ProjectsApi()
    const view = await open(api)
    await view.submit('project-form')
    expect(view.wrapper.text()).toContain('Write the name of the project.')
    expect(view.wrapper.text()).toContain('Choose the client.')
    await view.fill({ name: 'Shop', price: '9000' })
    await client(view, 'Delta')
    await view.submit('project-form')
    expect(api.calls('POST', '/projects')[0]!.body).toMatchObject({ name: 'Shop', status: 'active', billing_type: 'fixed', currency: 'EGP', contract_amount: egp(900_000), hourly_rate: null })
    await arrive(/\/en\/app\/projects\/01jnew/)
    expect(view.toasts()).toContain('The project was added.')
  })

  it('needs the price of an hour for work by the hour, and says what that switched on, with a way back', async () => {
    const api = new ProjectsApi([...everyKey, 'entitlements.manage'])
    api.switchesOn = ['time_tracking']
    const view = await open(api)
    await view.wrapper.get('input[value="hourly"]').setValue(true)
    await view.fill({ name: 'Care' })
    await client(view, 'Delta')
    await view.submit('project-form')
    expect(view.wrapper.text()).toContain('Write the price of an hour.')
    await view.fill({ rate: '350' })
    const before = api.calls('GET', '/me/capabilities').length
    await view.submit('project-form')
    await arrive(/\/en\/app\/projects\/01jnew/)
    expect(api.calls('POST', '/projects').at(-1)!.body).toMatchObject({ billing_type: 'hourly', contract_amount: null, hourly_rate: egp(35_000) })
    expect(api.calls('GET', '/me/capabilities').length).toBe(before + 1)
    expect(view.text('modules-notice')).toContain('Time tracking')
    await view.press('modules-undo')
    expect(api.calls('PATCH', '/modules/time_tracking')[0]!.body).toEqual({ enabled: false })
    expect(view.has('modules-notice')).toBe(false)
  })

  it('says that it may be there when no answer came', async () => {
    const api = new ProjectsApi()
    const view = await open(api)
    await view.fill({ name: 'Shop' })
    await client(view, 'Delta')
    loseAnswers('POST', '/projects')
    await view.submit('project-form')
    expect(view.text('project-unsure')).toContain('may have been added')
    expect(view.field('name')).toBe('Shop')
  })

  it('sends only what is different, and keeps the client of one that is billed', async () => {
    const api = new ProjectsApi()
    const view = await open(api, `${page}/edit`)
    expect(view.has('project-billed')).toBe(true)
    expect(view.get('contact-picker').attributes('disabled')).toBeDefined()
    await view.fill({ status: 'done' })
    await view.submit('project-form')
    expect(api.calls('PATCH', `/projects/${ids.website}`)[0]!.body).toEqual({ status: 'done' })
    await arrive(page)
  })

  it('puts what the API refuses next to its field, also behind "More"', async () => {
    const api = new ProjectsApi()
    api.on('PATCH', '/projects/*', fail(422, 'validation_failed', { fields: { budget: ['Too much.'] } }))
    const view = await open(api, `/en/app/projects/${ids.book}/edit`)
    await view.fill({ name: 'Another' })
    await view.submit('project-form')
    expect(view.wrapper.text()).toContain('Too much.')
    expect((document.activeElement as HTMLInputElement).name).toBe('budget')
  })

  it('asks before what is typed goes away', async () => {
    const view = await open(new ProjectsApi())
    await view.fill({ name: 'Shop' })
    await leave('/en/app/projects')
    expect(view.path()).toBe('/en/app/projects/new')
    expect(view.text('unsaved')).toContain('not saved')
  })

  it('deletes one that nothing belongs to, and says why not otherwise', async () => {
    const api = new ProjectsApi()
    const view = await open(api, `/en/app/projects/${ids.menu}/edit`)
    await view.press('project-delete')
    await view.inDialog('confirm')
    expect(view.dialog().text()).toContain('Mark it as done or cancelled instead')
    api.projects = api.projects.map((project) => ({ ...project, minutes: { worked: 0, billable: 0 } }))
    await view.inDialog('confirm')
    await arrive('/en/app/projects')
    expect(shownIds(view)).not.toContain(ids.menu)
  })

  it('is not there for who may not change it', async () => {
    const view = await open(projectViewer(), `${page}/edit`)
    expect(view.has('no-change')).toBe(true)
    expect(view.has('project-form')).toBe(false)
  })
})

describe('the widget of the home page', () => {
  it('says how far each one is paid', async () => {
    const view = await openPage('/en/app', new ProjectsApi())
    const text = bare(view.text('projects-widget'))
    expect(text).toMatch(/Website redesign.*1 of 3 stages paid.*Menu app.*EGP 400 an hour.*Brand identity.*EGP 6,500 of EGP 18,500 paid/)
  })

  it('counts stages the Arabic way', async () => {
    const api = new ProjectsApi()
    api.projects = [0, 1, 2, 3].map((paid) => data.project(`p${paid}`, `${paid}`, { milestone_counts: { total: 5, paid } }))
    const view = await openPage('/app', api)
    const text = bare(view.text('projects-widget'))
    for (const words of ['لم تُدفع أي مرحلة من 5', 'دُفعت مرحلة من 5', 'دُفعت مرحلتان من 5', 'دُفعت 3 مراحل من 5']) expect(text).toContain(words)
  })

  it('is there only where the capabilities have it', async () => {
    const api = new ProjectsApi()
    api.capabilities[shell.ids.personal] = { ...api.capabilities[shell.ids.personal]!, widgets: [] }
    const view = await openPage('/en/app', api)
    expect(view.has('projects-widget')).toBe(false)
  })
})
