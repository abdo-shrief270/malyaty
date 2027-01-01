import { describe, expect, it } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { isAnswerLost, useCapabilities, useRouter, useUnsavedGuard, useWorkspaceApi } from '#imports'
import * as data from './fixtures/data'
import { fail, FakeApi } from './support/fake-api'
import { addMessages, isolateTests, open, settle } from './support/nuxt'

// A page whose feature we stopped for everybody for now: what people see in its place, and what happens to typed words.

isolateTests()

// A page of a feature layer, as the build makes it: with the module in its meta. It asks the API, and has a form for who
// may use it.
const Page = defineComponent({
  setup() {
    const words = ref('')
    const { can } = useCapabilities()
    useUnsavedGuard(() => words.value !== '')
    const ask = () => useWorkspaceApi().get('/fx').catch(() => undefined)
    return () => h('div', { 'data-testid': 'fx-page' }, [
      can('fx_ledger.view') && h('input', { 'data-testid': 'fx-words', value: words.value, onInput: (event: Event) => (words.value = (event.target as HTMLInputElement).value) }),
      h('button', { 'data-testid': 'fx-ask', onClick: () => void ask() }),
    ])
  },
})

function start(capabilities = data.fullCapabilities) {
  addMessages({ ar: { modules: { fx_ledger: { name: 'الدفتر' } } }, en: { modules: { fx_ledger: { name: 'Ledger' } } } })
  const meta = { layout: 'app', middleware: ['auth', 'workspace'], featureModule: 'fx_ledger' }
  useRouter().addRoute({ name: 'fx-paused___ar', path: '/app/fx-paused', component: Page, meta: meta as never })
  useRouter().addRoute({ name: 'fx-paused___en', path: '/en/app/fx-paused', component: Page, meta: meta as never })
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
