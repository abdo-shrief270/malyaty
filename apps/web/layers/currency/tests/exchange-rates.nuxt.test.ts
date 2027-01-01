import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as data from './fixtures/currency'
import { CurrencyApi, viewer } from './support/currency-api'

// The page of the exchange rates under the settings.
isolateTests()
beforeEach(() => void vi.useFakeTimers({ toFake: ['Date'], now: new Date(`${data.today}T09:00:00Z`) }))

const path = '/en/app/settings/exchange-rates'
type View = Awaited<ReturnType<typeof open>>

const click = async (view: View, testId: string) => {
  await view.get(testId).trigger('click')
  await settle()
}
const row = (view: View, code: string) => view.wrapper.get(`[data-currency="${code}"]`)
const codes = (view: View) => view.get('rates').findAll('[data-currency]').map((item) => item.attributes('data-currency'))
const said = (view: View, code: string) => row(view, code).findAll('[data-testid="exchange-rate"]').map((item) => item.text())
const source = (view: View, code: string) => row(view, code).get('[data-testid="rate-source"]').text()
const dialog = (view: View) => view.wrapper.get('dialog[open]')
const isOpen = (view: View) => view.wrapper.find('dialog[open]').exists()
const search = async (view: View, text: string) => {
  await view.wrapper.get('input[name="search"]').setValue(text)
  await settle()
}
const pick = async (view: View, day: string) => {
  await view.get('day').setValue(day)
  await settle()
}
const write = async (view: View, text: string) => {
  await dialog(view).get('[data-testid="rate-input"]').setValue(text)
  await settle()
}
const save = async (view: View) => {
  await dialog(view).get('form').trigger('submit')
  await settle()
}
const preview = (view: View) => dialog(view).get('[data-testid="rate-preview"]').findAll('[data-testid="exchange-rate"]').map((item) => item.text())

describe('the rates of a day', () => {
  it("is a section of the workspace's settings, with today's rates in sentences", async () => {
    const api = new CurrencyApi()
    const view = await open(path, api)
    expect(view.get('settings-nav').get('[data-settings-key="exchange-rates"]').attributes('aria-current')).toBe('page')
    expect(view.get('day-shown').text()).toBe('Today, 22 Dec 2026')
    expect((view.get('day').element as HTMLInputElement).value).toBe(data.today)
    expect(api.calls('GET', '/exchange-rates')[0]?.query.get('on')).toBeNull()
    expect(said(view, 'USD')).toEqual(['1 USD = 54.23 EGP', '1 EGP = 0.01844 USD'])
    expect(said(view, 'LBP')[0]).toBe('1 EGP ≈ 1,650.38 LBP')
    expect(said(view, 'JPY')).toEqual(['1 EGP = 2.8825 JPY', '1 JPY = 0.3469 EGP'])
    expect(source(view, 'USD')).toBe('Daily rate, 22 Dec 2026')
    // The feed stopped having this one a week ago.
    expect(source(view, 'SYP')).toBe('Older daily rate, 15 Dec 2026')
    expect(view.wrapper.text()).toContain('The daily rates come from Frankfurter.')
  })

  it("starts with the region's currencies, and has the others behind a button", async () => {
    const view = await open(path, new CurrencyApi())
    expect(codes(view).slice(0, 4)).toEqual(['USD', 'EUR', 'GBP', 'SAR'])
    expect(codes(view)).not.toContain('KRW')
    expect(codes(view)).not.toContain('EGP')
    await click(view, 'show-all')
    expect(codes(view)).toHaveLength(Object.keys(data.perDollar).length - 1)
    expect(view.find('show-all').exists()).toBe(false)
  })

  it('finds any currency, in both languages, also one without a rate', async () => {
    const view = await open(path, new CurrencyApi())
    await search(view, 'won')
    expect(codes(view)).toEqual(['KPW', 'KRW'])
    expect(source(view, 'KPW')).toBe('No rate for this day or before it')
    await search(view, 'إيراني')
    expect(codes(view)).toEqual(['IRR'])
    expect(said(view, 'IRR')[1]).toBe('1 IRR = 0.00003874 EGP')
    await search(view, 'zzz')
    expect(view.get('no-match').text()).toBe('No currency matches "zzz".')
  })

  it('shows another day and marks what is older than it', async () => {
    const api = new CurrencyApi()
    const view = await open(path, api)
    await pick(view, '2026-12-20')
    expect(view.get('day-shown').text()).toBe('On 20 Dec 2026')
    expect(source(view, 'USD')).toBe('Older daily rate, 18 Dec 2026')
    expect(api.calls('GET', '/exchange-rates').at(-1)?.query.get('on')).toBe('2026-12-20')
    await click(view, 'to-today')
    expect(view.get('day-shown').text()).toBe('Today, 22 Dec 2026')
    expect((view.get('day').element as HTMLInputElement).value).toBe(data.today)
  })

  it('does not ask for a day that is half typed or not allowed', async () => {
    const api = new CurrencyApi()
    const view = await open(path, api)
    for (const day of ['0002-12-20', '2026-12-23', '']) await pick(view, day)
    expect(api.calls('GET', '/exchange-rates')).toHaveLength(1)
    expect(view.wrapper.text()).not.toContain('Choose a day from')
    await view.get('day').trigger('blur')
    expect(view.wrapper.text()).toContain('Choose a day from 1 Jan 2000 to today.')
    await pick(view, '2026-12-01')
    expect(view.wrapper.text()).not.toContain('Choose a day from')
  })

  it('has its loading, error and empty states', async () => {
    const api = new CurrencyApi().on('GET', '/exchange-rates', fail(500, 'server_error'))
    const view = await open(path, api)
    expect(view.get('error-state').text()).toContain('API message for server_error')
    api.on('GET', '/exchange-rates', ok({ data: [], meta: { on: data.today, base_currency: 'EGP' } }))
    await view.get('error-state').get('button').trigger('click')
    expect(view.find('loading').exists()).toBe(true)
    await settle()
    expect(view.get('empty-state').text()).toContain('There are no rates for this day or before it.')
    await view.get('empty-state').get('button').trigger('click')
    await settle()
    expect(dialog(view).find('[data-testid="currency-picker"]').exists()).toBe(true)
  })

  it('still shows the rates when the names could not be loaded', async () => {
    const view = await open(path, new CurrencyApi().on('GET', '/currencies', fail(500, 'server_error')))
    expect(row(view, 'USD').text()).toContain('US Dollar')
  })

  it('reads in Arabic', async () => {
    const view = await open('/app/settings/exchange-rates', new CurrencyApi())
    expect(said(view, 'USD')[0]).toBe('1 US$ = 54.23 ج.م')
    expect(row(view, 'USD').text()).toContain('دولار أمريكي')
    expect(source(view, 'SYP')).toBe('سعر يومي أقدم، 15 ديسمبر 2026')
  })
})

describe('who may', () => {
  it('gives a viewer the rates without controls', async () => {
    const view = await open(path, viewer())
    expect(codes(view)).toContain('USD')
    expect(view.get('rates').findAll('button')).toHaveLength(0)
    expect(view.find('add-rate').exists()).toBe(false)
  })

  it('says so to who may not see rates, and asks for nothing', async () => {
    const api = new CurrencyApi([])
    const view = await open(path, api)
    expect(view.find('no-access').exists()).toBe(true)
    expect(api.calls('GET', '/exchange-rates')).toHaveLength(0)
    expect(view.get('settings-nav').find('[data-settings-key="exchange-rates"]').exists()).toBe(false)
  })

  it('explains that the module is off, with the way to the features for who may switch it on', async () => {
    const api = new CurrencyApi()
    api.isOff = true
    const view = await open(path, api)
    expect(view.get('module-off').text()).toContain('switched off in this workspace')
    expect(view.get('to-features').attributes('href')).toBe('/en/app/settings/features#module-multi_currency')
    expect(view.find('error-state').exists()).toBe(false)
  })

  it('tells others to ask', async () => {
    const api = viewer()
    api.capabilities[shell.ids.personal] = { ...shell.viewerCapabilities, permissions: ['multi_currency.view'] }
    api.isOff = true
    const view = await open(path, api)
    expect(view.find('to-features').exists()).toBe(false)
    expect(view.get('module-off').text()).toContain('Ask somebody who manages the workspace')
  })

  it('notices that the module was switched off meanwhile', async () => {
    const api = new CurrencyApi()
    const view = await open(path, api)
    await click(view, 'rate-edit-USD')
    api.isOff = true
    await write(view, '60')
    await save(view)
    expect(view.find('module-off').exists()).toBe(true)
    expect(view.find('rates').exists()).toBe(false)
  })
})

describe("the workspace's own rate", () => {
  it('is typed the way people say it, with both directions shown, and counts for the day only', async () => {
    const api = new CurrencyApi()
    const view = await open(path, api)
    await click(view, 'rate-edit-LBP')
    expect(dialog(view).text()).toContain('It counts on 22 Dec 2026 only')
    expect(dialog(view).get('[data-testid="rate-now"]').text()).toBe('Daily rate: 1 EGP ≈ 1,650.38 LBP')
    await write(view, '١٬٧٠٠')
    expect(preview(view)).toEqual(['1 EGP = 1,700 LBP', '1 LBP = 0.0005882 EGP'])
    await save(view)
    expect(isOpen(view)).toBe(false)
    expect(api.calls('PUT', '/exchange-rates/override')[0]?.body).toEqual({ on: data.today, base: 'EGP', quote: 'LBP', rate: '1700' })
    expect(said(view, 'LBP')[0]).toBe('1 EGP ≈ 1,700 LBP')
    expect(source(view, 'LBP')).toBe('Your rate, for this day only')
    expect(source(view, 'USD')).toContain('Daily rate')
    await pick(view, '2026-12-21')
    expect(source(view, 'LBP')).toBe('Daily rate, 21 Dec 2026')
  })

  it('can be typed the other way round, and warns about a number that is far off', async () => {
    const api = new CurrencyApi()
    const view = await open(path, api)
    await click(view, 'rate-edit-USD')
    await write(view, '0.0182')
    expect(dialog(view).find('[data-testid="rate-far"]').exists()).toBe(true)
    // The direction was wrong, not the number: it stays.
    await dialog(view).get('[data-testid="rate-turn"]').trigger('click')
    await settle()
    expect(preview(view)).toEqual(['1 EGP = 0.0182 USD', '1 USD = 54.95 EGP'])
    expect(dialog(view).find('[data-testid="rate-far"]').exists()).toBe(false)
    await save(view)
    expect(api.calls('PUT', '/exchange-rates/override')[0]?.body).toEqual({ on: data.today, base: 'EGP', quote: 'USD', rate: '0.0182' })
    // Said the way it was typed.
    expect(said(view, 'USD')[0]).toBe('1 EGP = 0.0182 USD')
  })

  it('says what is wrong with a number, before the API has to', async () => {
    const api = new CurrencyApi()
    const view = await open(path, api)
    await click(view, 'rate-edit-USD')
    await save(view)
    expect(dialog(view).get('[role="alert"]').text()).toBe('Write the rate.')
    for (const [text, message] of [['abc', 'Write a number, such as 54.23.'], ['0', 'The rate has to be above zero.'], ['0.123456789', 'at most 8 decimals'], ['999999999', '100,000,000 at most']]) {
      await write(view, text!)
      expect(dialog(view).get('[role="alert"]').text()).toContain(message)
    }
    await save(view)
    expect(api.calls('PUT', '/exchange-rates/override')).toHaveLength(0)
  })

  it('asks before a typed rate goes away, and keeps it when the feature is paused', async () => {
    const api = new CurrencyApi()
    const view = await open(path, api)
    await click(view, 'rate-edit-USD')
    await write(view, '60')
    await dialog(view).trigger('cancel')
    await settle()
    expect(view.get('unsaved').attributes('open')).toBeDefined()
    await view.get('unsaved').get('[data-testid="cancel"]').trigger('click')
    await settle()
    for (const [id, now] of Object.entries(api.capabilities)) api.capabilities[id] = { ...now, modules: { ...now.modules, multi_currency: { state: 'unavailable', reason: 'paused' } } }
    api.on('PUT', '/exchange-rates/override', fail(503, 'module_paused', { module: 'multi_currency' }))
    await save(view)
    expect(view.find('paused-notice').exists()).toBe(true)
    expect((view.get('rate-input').element as HTMLInputElement).value).toBe('60')
    await view.get('rate-cancel').trigger('click')
    await settle()
    await view.get('unsaved').get('[data-testid="confirm"]').trigger('click')
    await settle()
    expect(view.find('paused-page').exists()).toBe(true)
  })

  it('shows what the API refused, at the field or over the form', async () => {
    const api = new CurrencyApi().on('PUT', '/exchange-rates/override', fail(422, 'validation_failed', { fields: { rate: ['Enter a rate above zero.'] } }))
    const view = await open(path, api)
    await click(view, 'rate-edit-USD')
    await write(view, '60')
    await save(view)
    expect(dialog(view).get('[role="alert"]').text()).toBe('Enter a rate above zero.')
    expect(dialog(view).find('[data-testid="rate-form-error"]').exists()).toBe(false)
    api.on('PUT', '/exchange-rates/override', fail(422, 'validation_failed', { fields: { on: ['This day is not over there yet.'] } }))
    await save(view)
    expect(dialog(view).get('[data-testid="rate-form-error"]').text()).toBe('This day is not over there yet.')
    api.on('PUT', '/exchange-rates/override', fail(403, 'forbidden'))
    await save(view)
    expect(dialog(view).get('[data-testid="rate-form-error"]').text()).toBe('API message for forbidden')
    expect(codes(view)).toContain('USD')
  })

  it('is set for a currency nobody has a rate for, chosen in the form', async () => {
    const api = new CurrencyApi()
    const view = await open(path, api)
    await click(view, 'add-rate')
    await save(view)
    expect(dialog(view).get('[role="alert"]').text()).toBe('Choose a currency.')
    await dialog(view).get('[data-testid="currency-picker"]').setValue('zimb')
    await settle()
    await dialog(view).get('[data-option="ZWG"]').trigger('click')
    await settle()
    expect(dialog(view).find('[data-testid="rate-now"]').exists()).toBe(false)
    await write(view, '2.05')
    await save(view)
    expect(api.calls('PUT', '/exchange-rates/override')[0]?.body).toMatchObject({ base: 'ZWG', quote: 'EGP', rate: '2.05' })
    // On screen, though it is none of the usual ones.
    expect(said(view, 'ZWG')[0]).toBe('1 ZWG = 2.05 EGP')
  })

  it('is changed starting from the number that was typed; the same number is not sent', async () => {
    const api = new CurrencyApi()
    api.own = [{ on: data.today, base: 'EGP', quote: 'LBP', rate: '1700' }]
    const view = await open(path, api)
    await click(view, 'rate-edit-LBP')
    const field = () => dialog(view).get('[data-testid="rate-input"]').element as HTMLInputElement
    expect(field().value).toBe('1700')
    await dialog(view).get('[data-testid="rate-turn"]').trigger('click')
    await settle()
    expect(field().value).toBe('0.00058824')
    await dialog(view).get('[data-testid="rate-turn"]').trigger('click')
    await settle()
    await save(view)
    expect(isOpen(view)).toBe(false)
    expect(api.calls('PUT', '/exchange-rates/override')).toHaveLength(0)
  })

  it('is removed after a question, and the daily rate counts again', async () => {
    const api = new CurrencyApi()
    api.own = [{ on: data.today, base: 'USD', quote: 'EGP', rate: '60' }]
    const view = await open(path, api)
    expect(said(view, 'USD')[0]).toBe('1 USD = 60 EGP')
    await click(view, 'rate-remove-USD')
    expect(dialog(view).text()).toContain('On 22 Dec 2026 the daily rate counts again.')
    await dialog(view).get('[data-testid="confirm"]').trigger('click')
    await settle()
    const [call] = api.calls('DELETE', '/exchange-rates/override')
    expect(Object.fromEntries(call!.query)).toEqual({ on: data.today, base: 'USD', quote: 'EGP' })
    expect(isOpen(view)).toBe(false)
    expect(said(view, 'USD')[0]).toBe('1 USD = 54.23 EGP')
    expect(document.activeElement?.getAttribute('data-testid')).toBe('rate-edit-USD')
  })

  it('takes one that is gone already for removed, and shows any other refusal', async () => {
    const api = new CurrencyApi()
    api.own = [{ on: data.today, base: 'USD', quote: 'EGP', rate: '60' }]
    const view = await open(path, api)
    await click(view, 'rate-remove-USD')
    api.on('DELETE', '/exchange-rates/override', fail(500, 'server_error'))
    await dialog(view).get('[data-testid="confirm"]').trigger('click')
    await settle()
    expect(dialog(view).text()).toContain('API message for server_error')
    api.own = []
    api.on('DELETE', '/exchange-rates/override', fail(404, 'not_found'))
    await dialog(view).get('[data-testid="confirm"]').trigger('click')
    await settle()
    expect(isOpen(view)).toBe(false)
    expect(source(view, 'USD')).toContain('Daily rate')
  })

  it('shows the rate as it is now when no answer came back', async () => {
    const api = new CurrencyApi()
    api.own = [{ on: data.today, base: 'USD', quote: 'EGP', rate: '60' }]
    const view = await open(path, api)
    api.on('PUT', '/exchange-rates/override', ({ body }) => {
      api.own = [{ on: data.today, base: 'USD', quote: 'EGP', rate: String(body?.rate) }]
      throw new TypeError('Failed to fetch')
    })
    await click(view, 'rate-edit-USD')
    await write(view, '61')
    await save(view)
    expect(dialog(view).text()).toContain('We could not reach the service.')
    expect((dialog(view).get('[data-testid="rate-input"]').element as HTMLInputElement).value).toBe('61')
    expect(said(view, 'USD')[0]).toBe('1 USD = 61 EGP')
    await dialog(view).findAll('button').find((button) => button.text() === 'Cancel')!.trigger('click')
    await settle()

    api.on('DELETE', '/exchange-rates/override', () => {
      api.own = []
      return fail(504, 'server_error')
    })
    ;(view.get('rate-remove-USD').element as HTMLElement).focus()
    await click(view, 'rate-remove-USD')
    await dialog(view).get('[data-testid="confirm"]').trigger('click')
    await settle()
    expect(said(view, 'USD')[0]).toBe('1 USD = 54.23 EGP')
    await dialog(view).get('[data-testid="cancel"]').trigger('click')
    await settle()
    expect(document.activeElement?.getAttribute('data-testid')).toBe('rate-edit-USD')
  })

  it('does not keep a removed rate on screen when the list cannot be loaded again', async () => {
    const api = new CurrencyApi()
    api.own = [{ on: data.today, base: 'USD', quote: 'EGP', rate: '60' }]
    const view = await open(path, api)
    await click(view, 'rate-remove-USD')
    api.on('GET', '/exchange-rates', fail(500, 'server_error'))
    await dialog(view).get('[data-testid="confirm"]').trigger('click')
    await settle()
    expect(view.find('rates').exists()).toBe(false)
    expect(view.find('error-state').exists()).toBe(true)
  })
})
