import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { isAnswerLost, useCapabilities, useRouter, useUnsavedGuard, useWorkspaceApi } from '#imports'
import * as data from './fixtures/data'
import { holdBack } from '../layers/admin/tests/support/view'
import { fail, FakeApi, ok } from './support/fake-api'
import { addMessages, isolateTests, open, settle } from './support/nuxt'

// A page whose feature we stopped for everybody for now: what people see in its place, and what happens to typed words.

isolateTests()
afterEach(() => void vi.restoreAllMocks())

// A page of a feature layer, as the build makes it: with the module in its meta. It asks the API, and has a form for who
// may use it.
const Page = defineComponent({
  setup() {
    const words = ref('')
    const router = useRouter()
    const { can } = useCapabilities()
    useUnsavedGuard(() => words.value !== '')
    const ask = () => useWorkspaceApi().get('/fx').catch(() => undefined)
    const save = async () => {
      await useWorkspaceApi().post('/fx', { words: words.value })
      words.value = ''
      await router.push('/en/app/fx-paused/saved')
    }
    return () => h('div', { 'data-testid': 'fx-page' }, [
      can('fx_ledger.view') && h('input', { 'data-testid': 'fx-words', value: words.value, onInput: (event: Event) => (words.value = (event.target as HTMLInputElement).value) }),
      h('button', { 'data-testid': 'fx-ask', onClick: () => void ask() }),
      h('button', { 'data-testid': 'fx-save', onClick: () => void save() }),
    ])
  },
})
// The record that was saved, of the same feature.
const Saved = defineComponent({ setup: () => () => h('p', { 'data-testid': 'fx-saved' }, 'Two boxes') })

function start(capabilities = data.fullCapabilities) {
  addMessages({ ar: { modules: { fx_ledger: { name: 'الدفتر' } }, nav: { fx_ledger: 'الدفتر' } }, en: { modules: { fx_ledger: { name: 'Ledger' } }, nav: { fx_ledger: 'Ledger' } } })
  const meta = { layout: 'app', middleware: ['auth', 'workspace'], featureModule: 'fx_ledger' }
  useRouter().addRoute({ name: 'fx-paused___ar', path: '/app/fx-paused', component: Page, meta: meta as never })
  useRouter().addRoute({ name: 'fx-paused___en', path: '/en/app/fx-paused', component: Page, meta: meta as never })
  useRouter().addRoute({ name: 'fx-saved___en', path: '/en/app/fx-paused/saved', component: Saved, meta: meta as never })
  const api = new FakeApi({ ...data.user, last_workspace_id: data.ids.shop })
  api.workspaces = [data.shop]
  api.capabilities[data.ids.shop] = { ...capabilities, permissions: [...capabilities.permissions, 'fx_ledger.view'] }
  return api
}

/** We stop the feature: the capabilities say so, and its routes answer 503. */
function stop(api: FakeApi): void {
  api.capabilities[data.ids.shop] = { ...data.pausedCapabilities, permissions: [...data.pausedCapabilities.permissions, 'fx_ledger.view'] }
  api.on('GET', '/fx', fail(503, 'module_paused', { module: 'fx_ledger', message: 'We are fixing the list. Your records are safe.' }))
}

describe('a page of a paused feature', () => {
  it('opened by its address, says so in the words we chose, with a way home', async () => {
    const view = await open('/en/app/fx-paused', start(data.pausedCapabilities))
    expect(view.find('fx-page').exists()).toBe(false)
    expect(view.get('page-title').text()).toBe('Ledger is paused for now')
    expect(view.get('paused-message').text()).toBe('We are fixing the list. Your records are safe.')
    expect(view.get('paused-home').attributes('href')).toBe('/en/app')
    await useRouter().push('/en/app')
    await settle()
    expect(view.get('page-title').text()).toBe('Home')
    expect(view.find('paused-page').exists()).toBe(false)
  })

  it('reads the capabilities again on 503 module_paused, and takes the place of the page that was open', async () => {
    const api = start()
    const view = await open('/en/app/fx-paused', api)
    expect(view.find('fx-page').exists()).toBe(true)
    stop(api)
    await view.get('fx-ask').trigger('click')
    await settle()
    expect(api.calls('GET', '/me/capabilities')).toHaveLength(2)
    expect(view.find('fx-page').exists()).toBe(false)
    expect(view.get('page-title').text()).toBe('Ledger is paused for now')
  })

  it('goes away when the feature is back', async () => {
    const api = start(data.pausedCapabilities)
    const view = await open('/en/app/fx-paused', api)
    await view.get('paused-again').trigger('click')
    await settle()
    expect(view.get('paused-page').text()).toContain('It is still paused.')
    api.capabilities[data.ids.shop] = data.fullCapabilities
    await view.get('paused-again').trigger('click')
    await settle()
    expect(view.find('paused-page').exists()).toBe(false)
    expect(view.find('fx-page').exists()).toBe(true)
  })

  it('keeps what is typed, says it cannot be saved now, and gives the place up once it is cleared', async () => {
    const api = start()
    const view = await open('/en/app/fx-paused', api)
    await view.get('fx-words').setValue('Two boxes')
    stop(api)
    await view.get('fx-ask').trigger('click')
    await settle()
    expect(view.get('paused-notice').text()).toContain('What you typed is still here')
    expect((view.get('fx-words').element as HTMLInputElement).value).toBe('Two boxes')
    await view.get('fx-words').setValue('')
    await settle()
    expect(view.find('fx-page').exists()).toBe(false)
    expect(view.find('paused-page').exists()).toBe(true)
  })

  it('reads in Arabic, with a sentence of its own when the API gives none', async () => {
    const api = start({ ...data.pausedCapabilities, modules: { fx_ledger: { state: 'unavailable', reason: 'paused' } } })
    const view = await open('/app/fx-paused', api)
    expect(view.get('page-title').text()).toBe('ميزة الدفتر متوقفة مؤقتًا')
    expect(view.get('paused-message').text()).toBe('نصلح شيئًا فيها الآن. ما سجلته محفوظ.')
  })

  it('says nothing on the pages of other features, or for another reason', async () => {
    const api = start({ ...data.pausedCapabilities, modules: { ...data.pausedCapabilities.modules, fx_ledger: { state: 'unavailable', reason: 'plan' } } })
    const view = await open('/en/app/fx-paused', api)
    expect(view.find('paused-page').exists()).toBe(false)
  })

  it('is a refusal, not an answer that got lost: nothing was saved', async () => {
    const api = start()
    await open('/en/app/fx-paused', api)
    api.on('POST', '/fx', fail(503, 'module_paused')).on('POST', '/fy', fail(503, 'server_error'))
    const lost = (path: string) => useWorkspaceApi().post(path).then(() => false, isAnswerLost)
    expect(await lost('/fx')).toBe(false)
    expect(await lost('/fy')).toBe(true)
  })
})

/** We turn it on again: the capabilities say so as soon as they are asked. */
function resume(api: FakeApi): void {
  api.capabilities[data.ids.shop] = { ...data.fullCapabilities, permissions: [...data.fullCapabilities.permissions, 'fx_ledger.view'] }
  api.on('GET', '/fx', ok({ data: [] }))
}
const asked = (api: FakeApi): number => api.calls('GET', '/me/capabilities').length

/** Lets time go by, for what asks the clock. */
function later(milliseconds: number): void {
  const now = Date.now()
  vi.spyOn(Date, 'now').mockImplementation(() => now + milliseconds)
}
async function go(path: string): Promise<void> {
  await useRouter().push(path)
  await settle()
}
/** Somebody comes back to the tab. */
async function comeBack(): Promise<void> {
  document.dispatchEvent(new Event('visibilitychange'))
  await settle()
}

describe('a feature that was paused and works again', () => {
  it('comes back with the next page, asked for once a minute at the most', async () => {
    const api = start(data.pausedCapabilities)
    const view = await open('/en/app', api)
    expect(view.wrapper.find('[data-nav-key="fx_ledger"]').exists()).toBe(false)
    resume(api)
    await go('/en/app/settings/profile')
    expect(asked(api)).toBe(1)
    later(61_000)
    await go('/en/app/settings/security')
    expect(asked(api)).toBe(2)
    expect(view.wrapper.find('[data-nav-key="fx_ledger"]').exists()).toBe(true)
    later(200_000)
    await go('/en/app')
    await comeBack()
    expect(asked(api)).toBe(2)
  })

  it('comes back when the tab is looked at again, and a filter in the address is no other page', async () => {
    const api = start(data.pausedCapabilities)
    const view = await open('/en/app/settings/profile', api)
    await comeBack()
    later(61_000)
    await go('/en/app/settings/profile?show=all')
    expect(asked(api)).toBe(1)
    await comeBack()
    await comeBack()
    expect(asked(api)).toBe(2)
    resume(api)
    later(122_000)
    await comeBack()
    expect(asked(api)).toBe(3)
    expect(view.wrapper.find('[data-nav-key="fx_ledger"]').exists()).toBe(true)
  })

  it('is asked for by the page that says it is paused, once, and says that it is back', async () => {
    const api = start(data.pausedCapabilities)
    const view = await open('/en/app', api)
    later(5000)
    await go('/en/app/fx-paused')
    expect(asked(api)).toBe(2)
    expect(view.find('paused-page').exists()).toBe(true)
    await go('/en/app')
    resume(api)
    later(10_000)
    await go('/en/app/fx-paused')
    expect(asked(api)).toBe(3)
    expect(view.find('fx-page').exists()).toBe(true)
    expect(view.get('toasts').text()).toContain('Ledger is working again.')
  })

  it('shows what was saved and not that it is paused, also while it is asked again', async () => {
    const api = start()
    const view = await open('/en/app/fx-paused', api)
    await view.get('fx-words').setValue('Two boxes')
    stop(api)
    await view.get('fx-ask').trigger('click')
    await settle()
    expect(view.find('paused-notice').exists()).toBe(true)
    resume(api)
    api.on('POST', '/fx', { status: 201, body: { data: {} } })
    const letThrough = holdBack('GET', '/me/capabilities')
    await view.get('fx-save').trigger('click')
    await settle()
    expect(view.find('fx-saved').exists()).toBe(true)
    expect(view.find('paused-page').exists()).toBe(false)
    expect(view.find('paused-notice').exists()).toBe(false)
    await letThrough()
    expect(asked(api)).toBe(3)
    expect(view.find('fx-saved').exists()).toBe(true)
    // The word about the save is enough.
    expect(view.get('toasts').text()).toBe('')
  })

  it('says that it is paused after a save when it still is, or is so again', async () => {
    const api = start()
    const view = await open('/en/app/fx-paused', api)
    await view.get('fx-words').setValue('Two boxes')
    stop(api)
    await view.get('fx-ask').trigger('click')
    await settle()
    api.on('POST', '/fx', { status: 201, body: { data: {} } })
    await view.get('fx-save').trigger('click')
    await settle()
    expect(view.find('paused-page').exists()).toBe(true)
  })

  it('leaves the focus in the page after "Check again", whatever the answer is', async () => {
    const api = start(data.pausedCapabilities)
    const view = await open('/en/app/fx-paused', api)
    const again = async () => {
      const button = view.get('paused-again')
      ;(button.element as HTMLElement).focus()
      await button.trigger('click')
      // As browsers do with a button that is off.
      ;(document.activeElement as HTMLElement | null)?.blur()
      await settle()
    }
    await again()
    expect(document.activeElement?.getAttribute('data-testid')).toBe('paused-again')
    resume(api)
    await again()
    expect(view.find('fx-page').exists()).toBe(true)
    expect(document.activeElement?.id).toBe('main')
    expect(view.get('toasts').get('[role="status"]').text()).toContain('Ledger is working again.')
  })

  it('reads in Arabic', async () => {
    const api = start(data.pausedCapabilities)
    const view = await open('/app/fx-paused', api)
    resume(api)
    await view.get('paused-again').trigger('click')
    await settle()
    expect(view.get('toasts').text()).toContain('عادت ميزة الدفتر إلى العمل.')
  })

  it('says nothing when asking by itself fails, and asks again later', async () => {
    const api = start(data.pausedCapabilities)
    const view = await open('/en/app', api)
    api.on('GET', '/me/capabilities', fail(502, 'server_error'))
    later(61_000)
    await comeBack()
    expect(asked(api)).toBe(2)
    expect(view.find('refresh-notice').exists()).toBe(false)
    later(61_000)
    await comeBack()
    expect(asked(api)).toBe(3)
  })

  it('is not asked for while nothing is paused', async () => {
    const api = start()
    await open('/en/app', api)
    later(200_000)
    await go('/en/app/settings/profile')
    await comeBack()
    expect(asked(api)).toBe(1)
  })
})
