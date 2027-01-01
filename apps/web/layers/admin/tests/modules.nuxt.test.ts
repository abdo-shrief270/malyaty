import { afterEach, describe, expect, it, vi } from 'vitest'
import { fail, type FakeApi } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as admin from './fixtures/admin'
import { AdminApi } from './support/admin-api'
import { click, confirm, dialog, plain, type View } from './support/view'

// The features page: how much each is used, and stopping one for everybody while something in it is broken.

isolateTests()

const path = '/en/admin/modules'
const at = (key: string) => `/admin/modules/${key}/pause`
function start(): AdminApi {
  vi.useFakeTimers({ now: new Date('2026-12-22T15:00:00Z'), toFake: ['Date'] })
  const api = new AdminApi()
  api.modules = admin.modules
  return api
}
const cells = (view: View, key: string) => {
  const row = view.get('modules').findAll('tbody tr').find((item) => item.find(`[data-module="${key}"]`).exists())!
  return row.findAll('td').map((cell) => plain(cell.text()))
}
const press = async (view: View, key: string) => {
  await view.get(`switch-${key}`).get('button').trigger('click')
  await settle()
}
const isOn = (view: View, key: string) => view.get(`switch-${key}`).get('button').attributes('aria-checked')
const lost = (api: FakeApi, method: string, key: string, before: () => void) => api.on(method, at(key), () => (before(), { status: 502 }))

describe('the features', () => {
  it('shows who has each on, how many people used it this week, and a switch where one works', async () => {
    const api = start()
    const view = await open(path, api)
    expect(Object.fromEntries(api.calls('GET', '/admin/growth')[0]!.query)).toEqual({ days: '7' })
    expect(cells(view, 'transactions')[1]).toContain('1,240')
    expect(cells(view, 'transactions')[2]).toContain('498')
    expect(cells(view, 'transactions')[3]).toContain('Always on')
    expect(view.find('switch-transactions').exists()).toBe(false)
    // In nobody's list this week.
    expect(cells(view, 'budgets')[2]).toMatch(/0$/)
    expect(isOn(view, 'budgets')).toBe('true')
    expect(isOn(view, 'time_tracking')).toBe('false')
  })

  it('says in which plans each is, and opens to the rest of what there is to know', async () => {
    const view = await open(path, start())
    const line = (key: string) => view.get('modules').get(`[data-module="${key}"] [data-testid="module-line"]`).text()
    expect(line('transactions')).toMatch(/^Core/)
    expect(line('budgets')).toMatch(/^In all plans/)
    expect(plain(line('goals'))).toMatch(/^In: pro_yearly/)
    expect(line('vendors')).toMatch(/^In no plan/)
    expect(line('time_tracking')).toMatch(/^Paused for everyone since today/)
    const budgets = view.get('modules').get('[data-module="budgets"]')
    expect(budgets.get('[data-fact="required_by"]').text()).toBe('Goals')
    expect(budgets.get('[data-fact="enabled"]').text()).toBe('310 of 1,240')
  })

  it('names what a feature needs, without what is there for everybody', async () => {
    const api = start()
    api.modules = [...admin.modules, { key: 'assistant', core: false, requires: ['ai', 'tenancy', 'transactions'], required_by: [], workspace_types: ['personal', 'business'], plans: ['free'], workspaces_enabled: 3, pause: null }, { key: 'reports', core: true, requires: ['tenancy'], required_by: [], workspace_types: ['personal', 'business'], plans: ['free'], workspaces_enabled: 3, pause: null }]
    const view = await open(path, api)
    expect(view.get('modules').get('[data-module="assistant"] [data-fact="requires"]').text()).toBe('Transactions')
    expect(view.get('modules').find('[data-module="reports"] [data-fact="requires"]').exists()).toBe(false)
  })

  it('has no number of people without the growth section, and says so when it could not be asked', async () => {
    const api = start().read('/admin/growth', () => fail(500, 'server_error'))
    let view = await open(path, api)
    expect(view.get('people-error').text()).toContain('Try again')
    expect(cells(view, 'budgets')[2]).toContain('Not known')
    view.wrapper.unmount()
    const without = start()
    without.read('/admin/session', () => ({ status: 200, body: { data: { ...admin.session, sections: ['modules'] } } }))
    view = await open(path, without)
    expect(without.calls('GET', '/admin/growth')).toHaveLength(0)
    expect(cells(view, 'budgets')).toHaveLength(3)
  })

  it('shows what people read about each paused one, since when and by whom', async () => {
    const view = await open(path, start())
    const row = plain(view.get('paused').get('[data-paused="time_tracking"]').text())
    expect(row).toContain('since today')
    expect(row).toContain(`by ${admin.session.user.name}`)
    expect(row).toContain('We are fixing the timer. Your time is safe.')
    expect(row).toContain('نصلح العداد الآن. وقتك محفوظ.')
  })

  it('shows the standard sentence while nothing is paused', async () => {
    const api = start()
    api.modules = admin.modules.map((module) => ({ ...module, pause: null }))
    expect((await open(path, api)).get('paused').text()).toContain(admin.pausedWords.en)
  })
})

describe('pausing a feature', () => {
  it('asks first, with both languages open to change and the standard sentence in sight', async () => {
    const api = start()
    const view = await open(path, api)
    await press(view, 'budgets')
    const text = plain(dialog(view).text())
    expect(text).toContain('Pause Budgets for everyone?')
    expect(text).toContain('310 workspaces have it on.')
    expect(text).toContain('Goals')
    expect(text).toContain(admin.pausedWords.en)
    expect(text).toContain(admin.pausedWords.ar)
    expect(api.calls('POST', at('budgets'))).toHaveLength(0)
    await dialog(view).get('[name="message-en"]').setValue(' Back in an hour. ')
    await confirm(view)
    expect(api.calls('POST', at('budgets'))[0]?.body).toEqual({ message: { ar: null, en: 'Back in an hour.' } })
    expect(isOn(view, 'budgets')).toBe('false')
    const row = view.get('paused').get('[data-paused="budgets"]').text()
    expect(row).toContain('Back in an hour.')
    expect(row).toContain(admin.pausedWords.ar)
  })

  it('changes the message of one that is paused, and shows the standard sentence as an empty field', async () => {
    const api = start()
    api.modules = admin.modules.map((module) => (module.pause ? { ...module, pause: { ...module.pause, message: { ...admin.pausedWords, en: 'Nearly done.' } } } : module))
    const view = await open(path, api)
    await click(view, 'words-time_tracking')
    expect(plain(dialog(view).text())).toContain('What people read about')
    const field = (locale: string) => dialog(view).get(`[name="message-${locale}"]`)
    expect((field('ar').element as HTMLTextAreaElement).value).toBe('')
    expect((field('en').element as HTMLTextAreaElement).value).toBe('Nearly done.')
    await field('en').setValue('')
    await confirm(view)
    expect(api.calls('POST', at('time_tracking'))[0]?.body).toEqual({ message: { ar: null, en: null } })
    expect(view.get('paused').get('[data-paused="time_tracking"]').text()).toContain(admin.pausedWords.en)
  })

  it('asks before typed words go away', async () => {
    const view = await open(path, start())
    await press(view, 'budgets')
    await dialog(view).get('[name="message-en"]').setValue('Back soon')
    await dialog(view).get('[data-testid="cancel"]').trigger('click')
    await settle()
    expect(dialog(view).text()).toContain('Leave without saving?')
    await dialog(view).get('[data-testid="cancel"]').trigger('click')
    await settle()
    expect((dialog(view).get('[name="message-en"]').element as HTMLTextAreaElement).value).toBe('Back soon')
  })

  it('keeps the dialog and the words when the answer got lost, and shows what is there now', async () => {
    const api = start()
    const view = await open(path, api)
    await press(view, 'budgets')
    await dialog(view).get('[name="message-en"]').setValue('Back soon')
    lost(api, 'POST', 'budgets', () => {
      api.modules = api.modules.map((module) => (module.key === 'budgets' ? { ...module, pause: { since: '2026-12-22T14:59:00Z', by: null, message: { ...admin.pausedWords, en: 'Back soon' } } } : module))
    })
    await confirm(view)
    expect(dialog(view).text()).toContain('may have been saved')
    expect((dialog(view).get('[name="message-en"]').element as HTMLTextAreaElement).value).toBe('Back soon')
    expect(isOn(view, 'budgets')).toBe('false')
  })

  it('turns one on again at once', async () => {
    const api = start()
    const view = await open(path, api)
    await press(view, 'time_tracking')
    expect(api.calls('DELETE', at('time_tracking'))).toHaveLength(1)
    expect(isOn(view, 'time_tracking')).toBe('true')
    expect(view.get('paused').find('[data-paused="time_tracking"]').exists()).toBe(false)
  })

  it('is content with one that somebody else turned on first', async () => {
    const api = start()
    const view = await open(path, api)
    api.modules = api.modules.map((module) => ({ ...module, pause: null }))
    api.write('DELETE', at('time_tracking'), fail(404, 'not_found'))
    await press(view, 'time_tracking')
    expect(isOn(view, 'time_tracking')).toBe('true')
    expect(view.find('resume-error').exists()).toBe(false)
  })

  it('says so when the answer got lost, and shows it as it is now', async () => {
    const api = start()
    const view = await open(path, api)
    lost(api, 'DELETE', 'time_tracking', () => {
      api.modules = api.modules.map((module) => ({ ...module, pause: null }))
    })
    await press(view, 'time_tracking')
    expect(view.get('resume-error').text()).toContain('may have been saved')
    expect(isOn(view, 'time_tracking')).toBe('true')
  })
})

afterEach(() => {
  vi.useRealTimers()
})
