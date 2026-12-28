import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, reactive } from 'vue'
import { CurrencyPicker, MoneyInput } from '#components'
import { orderCurrencies, resetLayerState, searchCurrencies, useCurrencies, useExchangeRate, useExchangeRates } from '#imports'
import { currencyExponent, formatMoney } from '~/utils/money'
import { registerWidgets } from '~/utils/registries'
import * as shell from '../../../tests/fixtures/data'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as data from './fixtures/currency'
import { CurrencyApi } from './support/currency-api'

// What other layers use in their forms, inside a dashboard widget: <CurrencyPicker>, <MoneyInput>, useExchangeRate().
isolateTests()

const form = reactive({ currency: null as string | null, amount: null as number | null, invalid: false, of: 'EGP', negative: false, required: false, error: null as string | null })
const pair = reactive({ from: null as string | null, to: 'EGP' as string | null, on: null as string | null })
const sent = vi.fn()
let fx: ReturnType<typeof useExchangeRate>

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date(`${data.today}T09:00:00Z`) })
  Object.assign(form, { currency: null, amount: null, invalid: false, of: 'EGP', negative: false, required: false, error: null })
  Object.assign(pair, { from: null, to: 'EGP', on: null })
  sent.mockReset()
})

const Form = defineComponent({
  setup() {
    fx = useExchangeRate(() => pair.from, () => pair.to, () => pair.on)
    return () =>
      h('form', { onSubmit: (event: Event) => (event.preventDefault(), sent()) }, [
        h(CurrencyPicker, { modelValue: form.currency, 'onUpdate:modelValue': (code: string | null) => (form.currency = code), label: 'Currency', required: form.required, exclude: ['AED'] }),
        h(MoneyInput, {
          modelValue: form.amount, 'onUpdate:modelValue': (amount: number | null) => (form.amount = amount),
          invalid: form.invalid, 'onUpdate:invalid': (invalid: boolean) => (form.invalid = invalid),
          currency: form.of, negative: form.negative, error: form.error, label: 'Amount', name: 'amount',
        }),
      ])
  },
})

async function openForm(api = new CurrencyApi(), language: 'ar' | 'en' = 'en') {
  registerWidgets({ fx_form: Form })
  api.capabilities[shell.ids.personal] = { ...api.capabilities[shell.ids.personal]!, widgets: [{ key: 'fx_form', size: 'lg' }] }
  const view = await open(language === 'en' ? '/en/app' : '/app', api)
  await vi.waitFor(() => expect(view.find('currency-picker').exists()).toBe(true))
  await settle()
  return { view, api }
}

describe('CurrencyPicker', () => {
  async function openPicker(api?: CurrencyApi, language?: 'ar' | 'en') {
    const { view, api: used } = await openForm(api, language)
    const input = () => view.get('currency-picker')
    const list = () => view.get('currency-options')
    const act = (event: string, data = {}) => async () => {
      await input().trigger(event, data)
      await settle()
    }
    return {
      view,
      api: used,
      input,
      list,
      keys: () => list().findAll('[role="option"]').map((item) => item.attributes('data-option')),
      marked: () => list().findAll('[role="option"]').find((item) => item.attributes('id') === input().attributes('aria-activedescendant'))?.attributes('data-option'),
      value: () => (input().element as HTMLInputElement).value,
      click: act('click'),
      leave: act('blur'),
      press: (key: string) => act('keydown', { key })(),
      type: async (text: string) => {
        await input().setValue(text)
        await settle()
      },
    }
  }

  it("starts with the workspace's own currency and the region's, and has the others by code", async () => {
    const picker = await openPicker()
    await picker.click()
    expect(picker.keys().slice(0, 5)).toEqual(['EGP', 'USD', 'EUR', 'GBP', 'SAR'])
    expect(picker.keys().slice(-2)).toEqual(['ZMW', 'ZWG'])
    expect(picker.keys()).toHaveLength(data.currenciesIn('en').length - 1)
    expect(picker.keys()).not.toContain('AED')
    expect(picker.input().attributes('aria-controls')).toBe(picker.list().get('[role="listbox"]').attributes('id'))
  })

  it('finds by code and by name in both languages, and takes one with the keyboard', async () => {
    const picker = await openPicker()
    await picker.type('kw')
    expect(picker.keys()[0]).toBe('KWD')
    await picker.type('الدولار الأمريكي')
    expect(picker.keys()).toEqual(['USD'])
    await picker.type('lebanese')
    expect(picker.marked()).toBe('LBP')
    await picker.press('Enter')
    expect(form.currency).toBe('LBP')
    expect(picker.value()).toBe('LBP · Lebanese Pound')
    expect(picker.input().attributes('aria-expanded')).toBe('false')
    expect(sent).not.toHaveBeenCalled()
  })

  it('has its names in Arabic, and finds the English ones there too', async () => {
    form.currency = 'SAR'
    const picker = await openPicker(undefined, 'ar')
    expect(picker.value()).toBe('SAR · ريال سعودي')
    await picker.type('swiss')
    expect(picker.list().text()).toContain('فرنك سويسري')
    expect(picker.api.calls('GET', '/currencies')[0]?.headers['x-workspace-id']).toBeUndefined()
  })

  it('keeps the choice when it is left or closed, and can be emptied unless it is required', async () => {
    form.currency = 'USD'
    const picker = await openPicker()
    await picker.type('zzz')
    expect(picker.list().text()).toContain('No currency matches "zzz".')
    await picker.leave()
    expect([form.currency, picker.value()]).toEqual(['USD', 'USD · US Dollar'])
    await picker.click()
    expect(picker.marked()).toBe('USD')
    await picker.press('Escape')
    expect(picker.view.find('currency-options').exists()).toBe(false)

    form.required = true
    await settle()
    expect(picker.view.find('currency-clear').exists()).toBe(false)
    await picker.type('')
    await picker.leave()
    expect(form.currency).toBe('USD')
    form.required = false
    await settle()
    await picker.view.get('currency-clear').trigger('click')
    expect(form.currency).toBeNull()
  })

  it('works with the module off, shows a code that is not listed, and tries again after a failure', async () => {
    form.currency = 'HRK'
    const api = new CurrencyApi([]).on('GET', '/currencies', fail(500, 'server_error'))
    api.isOff = true
    const picker = await openPicker(api)
    expect(picker.value()).toBe('HRK · Croatian Kuna')
    api.on('GET', '/currencies', fail(500, 'server_error'))
    await picker.click()
    expect(picker.list().find('[data-testid="error-state"]').exists()).toBe(true)
    api.on('GET', '/currencies', ok({ data: data.currenciesIn('en') }))
    await picker.list().get('button').trigger('click')
    await settle()
    expect(picker.keys()).toContain('USD')
  })
})

describe('the list of currencies', () => {
  it('is loaded once, survives a change of workspace and not a change of user', async () => {
    const { api } = await openForm()
    const currencies = useCurrencies()
    await currencies.load()
    expect(api.calls('GET', '/currencies')).toHaveLength(1)
    resetLayerState('workspace')
    expect(currencies.list.value).not.toBeNull()
    resetLayerState('user')
    expect(currencies.list.value).toBeNull()
  })

  it('has the decimals of the API for every currency, also before it is loaded', async () => {
    await openForm(new CurrencyApi().on('GET', '/currencies', fail(500, 'server_error')))
    expect(data.currenciesIn('en').filter(({ code, minor_unit }) => currencyExponent(code) !== minor_unit)).toEqual([])
    expect(formatMoney(8950000, 'LBP', 'en')).toBe('LBP 89,500')
  })

  it('ranks the code over the name', () => {
    const list = orderCurrencies(data.currenciesIn('en'), 'EGP')
    const found = (query: string) => searchCurrencies(list, query).map((currency) => currency.code)
    expect(found('try')[0]).toBe('TRY')
    expect(found('€')[0]).toBe('EUR')
    expect(found('جنيه').slice(0, 2)).toEqual(['EGP', 'GBP'])
    expect(found('ليره')).toEqual(['LBP', 'SYP', 'TRY'])
    expect(found('dollar us')[0]).toBe('USD')
    expect(found('')).toHaveLength(list.length)
  })
})

describe('MoneyInput', () => {
  async function openMoney(language?: 'ar' | 'en') {
    const { view } = await openForm(undefined, language)
    const input = view.get('money-input')
    return {
      view,
      input,
      value: () => (input.element as HTMLInputElement).value,
      error: () => view.wrapper.find('form [role="alert"]').exists() ? view.wrapper.get('form [role="alert"]').text() : null,
      type: async (text: string) => {
        await input.trigger('focus')
        await input.setValue(text)
        await settle()
      },
      leave: async () => {
        await input.trigger('focusout')
        await settle()
      },
    }
  }

  it.each([
    ['EGP', '1250.5', 125050, '1,250.50'],
    ['EGP', '١٬٢٥٠٫٥', 125050, '1,250.50'],
    ['EGP', '1,250', 125000, '1,250'],
    ['KWD', '12.5', 12500, '12.500'],
    ['KWD', '0.005', 5, '0.005'],
    ['JPY', '1250', 1250, '1,250'],
    ['LBP', '89500', 8950000, '89,500'],
    ['EGP', '0', 0, '0'],
  ])('in %s %s is %i, shown as %s', async (currency, text, amount, shown) => {
    form.of = currency
    const money = await openMoney()
    await money.type(text)
    expect(form.amount).toBe(amount)
    expect(money.value()).toBe(text)
    await money.leave()
    expect(money.value()).toBe(shown)
    expect(form).toMatchObject({ amount, invalid: false })
  })

  it('lets somebody whose keypad has only a comma say that it is a decimal one', async () => {
    form.of = 'KWD'
    const money = await openMoney()
    await money.type('12,505')
    expect(form.amount).toBe(12505000)
    const button = money.view.get('money-read-other')
    expect(button.text()).toBe('I mean 12.505')

    // On the way there with the keyboard the button stays.
    await money.input.trigger('focusout', { relatedTarget: button.element })
    expect(money.view.find('money-read-other').exists()).toBe(true)
    await button.trigger('click')
    await settle()
    expect(form.amount).toBe(12505)
    expect(money.view.find('money-read-other').exists()).toBe(false)
    await money.leave()
    expect(money.value()).toBe('12.505')
  })

  it('does not ask about a comma that has one meaning', async () => {
    const money = await openMoney()
    await money.type('1,250')
    expect(money.view.get('money-reads-as').text()).toContain('1,250')
    expect(money.view.find('money-read-other').exists()).toBe(false)
  })

  it('says how many decimals there are, at once', async () => {
    const money = await openMoney()
    await money.type('12.345')
    expect(money.error()).toBe('EGP has at most 2 decimals.')
    expect(form).toMatchObject({ amount: null, invalid: true })
    expect(money.input.attributes('aria-invalid')).toBe('true')
    await money.type('12.34')
    expect(money.error()).toBeNull()
    expect(form).toMatchObject({ amount: 1234, invalid: false })
  })

  it('refuses what is no amount: words after leaving, a minus sign and too much at once', async () => {
    const money = await openMoney()
    await money.type('abc')
    expect(form.invalid).toBe(true)
    expect(money.error()).toBeNull()
    await money.leave()
    expect(money.error()).toBe('Write a number, such as 1250.50.')
    expect(money.value()).toBe('abc')
    await money.type('-5')
    expect(money.error()).toBe('Write the amount without a minus sign.')
    await money.type('99999999999999999')
    expect(money.error()).toBe('This amount is too large.')
    await money.type('')
    expect(money.error()).toBeNull()
    expect(form).toMatchObject({ amount: null, invalid: false })
  })

  it('takes a minus sign where one makes sense', async () => {
    form.negative = true
    const money = await openMoney()
    await money.type('-1200')
    await money.leave()
    expect([form.amount, money.value()]).toEqual([-120000, '-1,200'])
  })

  it('takes the commas out for editing, and says how it reads one that is typed', async () => {
    form.amount = 125000
    const money = await openMoney()
    expect(money.value()).toBe('1,250')
    await money.input.trigger('focus')
    expect(money.value()).toBe('1250')
    await money.type('12,5')
    expect(money.view.get('money-reads-as').text()).toBe('This is EGP 12.50')
    await money.type('12,500')
    expect(money.view.get('money-reads-as').text()).toBe('This is EGP 12,500')
    await money.leave()
    expect(money.view.get('money-reads-as').text()).toBe('')
  })

  it('keeps the selection when the commas go, so that typing takes the place of the amount', async () => {
    form.amount = 1_234_567_50
    const money = await openMoney()
    const input = money.input.element as HTMLInputElement
    const at = async (from: number, to: number) => {
      input.focus()
      // Some browsers and programs select right after the field has the focus.
      input.setSelectionRange(from, to)
      await settle()
      const now = [input.value, input.value.slice(input.selectionStart!, input.selectionEnd!), input.selectionEnd]
      input.blur()
      await settle()
      expect(money.value()).toBe('1,234,567.50')
      return now
    }
    expect(await at(0, 12)).toEqual(['1234567.50', '1234567.50', 10])
    // The caret behind "1,234", and "567" selected.
    expect(await at(5, 5)).toEqual(['1234567.50', '', 4])
    expect(await at(6, 9)).toEqual(['1234567.50', '567', 7])
    expect(await at(12, 12)).toEqual(['1234567.50', '', 10])
  })

  it('is as it was left when somebody comes back from another window', async () => {
    form.amount = 495_000
    const money = await openMoney()
    const input = money.input.element as HTMLInputElement
    input.focus()
    input.select()
    // The window loses the focus, the field in it stays the active one.
    await money.leave()
    await money.input.trigger('focus')
    expect([input.value, input.selectionStart, input.selectionEnd]).toEqual(['4950', 0, 4])
  })

  it('reads the number on screen again when the currency changes', async () => {
    const money = await openMoney()
    await money.type('12.50')
    await money.leave()
    form.of = 'KWD'
    await settle()
    expect(form.amount).toBe(12500)
    form.of = 'JPY'
    await settle()
    expect(form).toMatchObject({ amount: null, invalid: true })
    expect(money.error()).toBe('JPY has no decimals. Write a whole number.')
    form.of = 'EGP'
    await settle()
    expect(form).toMatchObject({ amount: 1250, invalid: false })
  })

  it('follows a value from outside, also together with its currency', async () => {
    const money = await openMoney()
    Object.assign(form, { of: 'KWD', amount: 1250500 })
    await settle()
    expect([money.value(), form.amount]).toEqual(['1,250.500', 1250500])
    Object.assign(form, { of: 'JPY', amount: 700 })
    await settle()
    expect([money.value(), form.amount]).toEqual(['700', 700])
    form.amount = null
    await settle()
    expect([money.value(), form.invalid]).toEqual(['', false])
  })

  it('names its currency and shows the error of the form', async () => {
    form.error = 'Too much for this account.'
    const money = await openMoney('ar')
    expect(money.view.get('money-currency').text()).toBe('ج.م')
    expect(money.view.get('money-currency').attributes('for')).toBe(money.input.attributes('id'))
    expect(money.input.attributes('dir')).toBe('ltr')
    expect(money.error()).toBe('Too much for this account.')
  })
})

describe('useExchangeRate', () => {
  it('gives the rate of a day in both directions, and asks once per day', async () => {
    const { api } = await openForm()
    expect(fx.status.value).toBe('idle')
    pair.from = 'USD'
    await Promise.resolve()
    expect(fx.status.value).toBe('loading')
    await settle()
    expect(fx.status.value).toBe('ready')
    expect(fx.rate.value).toMatchObject({ rate: '54.23', rate_on: data.today, source: 'feed' })
    Object.assign(pair, { from: 'EGP', to: 'LBP', on: data.today })
    await settle()
    expect(fx.rate.value?.source).toBe('feed')
    expect(api.calls('GET', '/exchange-rates')).toHaveLength(1)
    // A Sunday: the rate is of the Friday before.
    Object.assign(pair, { from: 'USD', to: 'EGP', on: '2026-12-20' })
    await settle()
    expect([fx.rate.value?.rate_on, fx.isOlder.value]).toEqual(['2026-12-18', true])
    // Nobody knows tomorrow: the newest rate is the one the API would take as well.
    pair.on = '2027-01-05'
    await settle()
    expect(fx.rate.value?.rate_on).toBe(data.today)
    expect(api.calls('GET', '/exchange-rates').map((call) => call.query.get('on'))).toEqual([null, '2026-12-20'])
  })

  it("follows the workspace's own rate as soon as it is set", async () => {
    pair.from = 'USD'
    await openForm()
    await useExchangeRates().setOwn({ on: data.today, base: 'USD', quote: 'EGP', rate: '60' })
    expect(fx.rate.value).toMatchObject({ rate: '60', source: 'override' })
    await useExchangeRates().removeOwn(data.today, 'USD', 'EGP')
    expect(fx.rate.value).toMatchObject({ rate: '54.23', source: 'feed' })
  })

  it('says when there is none, and is quiet when the module is off or the role has no rates', async () => {
    pair.from = 'ZWG'
    const { api } = await openForm()
    expect(fx.status.value).toBe('missing')
    Object.assign(pair, { from: 'USD', on: '1999-12-31' })
    await settle()
    expect(fx.status.value).toBe('missing')
    Object.assign(pair, { from: 'EGP', on: null })
    await settle()
    expect(fx.rate.value).toMatchObject({ rate: '1', source: 'same' })
    api.isOff = true
    Object.assign(pair, { from: 'USD', on: '2026-12-01' })
    await settle()
    expect([fx.status.value, fx.rate.value]).toEqual(['off', null])
  })

  it('asks for nothing without the permission', async () => {
    pair.from = 'USD'
    const { api } = await openForm(new CurrencyApi([]))
    expect(fx.status.value).toBe('off')
    expect(api.calls('GET', '/exchange-rates')).toHaveLength(0)
  })

  it('can be asked again after a failure', async () => {
    pair.from = 'USD'
    const { api } = await openForm(new CurrencyApi().on('GET', '/exchange-rates', fail(500, 'server_error')))
    expect(fx.status.value).toBe('error')
    api.on('GET', '/exchange-rates', () => ok({ data: api.rates(data.today), meta: { on: data.today, base_currency: 'EGP' } }))
    await fx.retry()
    expect(fx.status.value).toBe('ready')
  })

  it('forgets everything when the workspace changes', async () => {
    pair.from = 'USD'
    await openForm()
    const rates = useExchangeRates()
    expect(rates.ratesOf(null)).not.toBeNull()
    resetLayerState('workspace')
    expect(rates.ratesOf(null)).toBeNull()
  })
})
