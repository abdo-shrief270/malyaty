import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import type { Account } from '#layers/accounts/app/types/accounts'
import * as data from './fixtures/accounts'
import { AccountsApi } from './support/accounts-api'

// /app/accounts/start: the first accounts of a new workspace.
isolateTests()
beforeEach(() => void vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-22T09:00:00Z') }))
afterEach(() => vi.restoreAllMocks())

const path = '/en/app/accounts/start'
type View = Awaited<ReturnType<typeof open>>

function empty(persona: 'essentials' | 'freelancer' = 'essentials', keys = data.allKeys): AccountsApi {
  const api = new AccountsApi(keys, [])
  api.workspaces = [{ ...shell.personal, persona }]
  return api
}
const rows = (view: View) => view.wrapper.findAll('[data-row]').map((item) => item.attributes('data-row'))
const tick = async (view: View, key: string, on = true) => {
  await view.wrapper.get(`[data-row="${key}"] input[type="checkbox"]`).setValue(on)
  await settle()
}
const fill = async (view: View, name: string, value: string) => {
  await view.wrapper.get(`input[name="${name}"]`).setValue(value)
  await settle()
}
const save = async (view: View) => {
  await view.get('start-form').trigger('submit')
  await settle()
}
const sent = (api: AccountsApi) => api.calls('POST', '/accounts').map(({ body }) => body)
const home = (view: View) => vi.waitFor(() => expect(view.path()).toBe('/en/app'))

describe('the first accounts', () => {
  it('are added with what is in them, and lead to the home page', async () => {
    const api = empty()
    const view = await open(path, api)
    expect(rows(view)).toEqual(['cash', 'bank', 'wallet'])
    await fill(view, 'cash-amount', '1500')
    await tick(view, 'bank')
    await fill(view, 'bank-name', ' CIB ')
    await fill(view, 'bank-amount', '-20.5')
    await save(view)
    expect(sent(api)).toEqual([
      { type: 'cash', name: 'Cash', currency: 'EGP', opening_balance: data.egp(150_000) },
      { type: 'bank', name: 'CIB', currency: 'EGP', opening_balance: data.egp(-2_050) },
    ])
    await home(view)
    expect(view.get('toasts').text()).toContain('Your accounts are ready.')
  })

  it('offer a freelancer one in another currency', async () => {
    const api = empty('freelancer')
    const view = await open(path, api)
    expect(rows(view)).toEqual(['cash', 'bank', 'wallet', 'foreign'])
    await tick(view, 'cash', false)
    await tick(view, 'foreign')
    await fill(view, 'foreign-name', 'Payoneer')
    await fill(view, 'foreign-amount', '500')
    await save(view)
    expect(sent(api)).toEqual([{ type: 'bank', name: 'Payoneer', currency: 'USD', opening_balance: { amount: 50_000, currency: 'USD' } }])
  })

  it('may be empty, but need a name', async () => {
    const api = empty()
    const view = await open(path, api)
    await fill(view, 'cash-name', ' ')
    await save(view)
    expect(sent(api)).toEqual([])
    expect(document.activeElement?.getAttribute('name')).toBe('cash-name')
    await fill(view, 'cash-name', 'Pocket')
    await save(view)
    expect(sent(api)).toEqual([{ type: 'cash', name: 'Pocket', currency: 'EGP', opening_balance: data.egp(0) }])
  })

  it('stay added when a later one fails, and are not sent again', async () => {
    const api = empty()
    const view = await open(path, api)
    await tick(view, 'bank')
    let refused = true
    api.on('POST', '/accounts', ({ body }) => {
      if (body?.type === 'bank' && refused) return fail(503, 'service_unavailable')
      const created = data.account({ ...(body as Partial<Account>), id: `01jnew0000000000000000000${api.accounts.length}` })
      api.accounts = [...api.accounts, created]
      return { status: 201, body: { data: created, meta: { modules_enabled: [] } } }
    })
    await save(view)
    expect(view.path()).toBe(path)
    expect(view.find('form-error').exists()).toBe(true)
    expect(view.wrapper.get('[data-row="cash"]').find('[data-testid="row-added"]').exists()).toBe(true)
    refused = false
    await save(view)
    expect(sent(api).map((body) => body?.type)).toEqual(['cash', 'bank', 'bank'])
    await home(view)
  })

  it('are not added twice when an answer is lost', async () => {
    const api = empty()
    const view = await open(path, api)
    api.on('POST', '/accounts', ({ body }) => {
      api.accounts = [data.account({ ...(body as Partial<Account>), id: data.ids.cash })]
      throw new TypeError('Failed to fetch')
    })
    await save(view)
    expect(sent(api)).toHaveLength(1)
    await home(view)
  })

  it('can wait', async () => {
    const view = await open(path, empty())
    expect(view.get('later').attributes('href')).toBe('/en/app')
  })
})

describe('who does not start here', () => {
  it('somebody with accounts sees them', async () => {
    const view = await open(path, new AccountsApi())
    await vi.waitFor(() => expect(view.path()).toBe('/en/app/accounts'))
  })

  it('who may not add one goes home', async () => {
    const view = await open(path, empty('essentials', ['accounts.view']))
    await home(view)
  })
})
