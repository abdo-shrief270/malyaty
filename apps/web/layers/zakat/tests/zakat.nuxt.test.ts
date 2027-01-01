import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useWorkspaces } from '#imports'
import * as shell from '../../../tests/fixtures/data'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { arrive, holdAnswers, leave, loseAnswers, onFixtureDay, openPage, toShop, type Page } from '../../transactions/tests/support/view'
import { wordsOf } from '../../budgets/tests/support/words'
import * as data from './fixtures/zakat'
import { everyKey, ZakatApi, zakatViewer } from './support/zakat-api'

// Zakat: the estimate and how it is worked out, paying all of it or a part, the years before, and what counts.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids, egp } = data
const ZAKAT = '/en/app/zakat'
const SETUP = `${ZAKAT}/setup`
const textOf = (view: Page, testId: string) => wordsOf(view.get(testId))
const line = (view: Page, name: string) => wordsOf(view.wrapper.get(`[data-zakat-line="${name}"]`))
const isOpen = (view: Page) => view.wrapper.find('dialog[open]').exists()
/** In a workspace with others in it. */
async function openShared(): Promise<Page> {
  const view = await openPage('/en/app', new ZakatApi())
  await useWorkspaces().open(shell.ids.shop)
  await leave(ZAKAT)
  await arrive(ZAKAT)
  return view
}
const payments = (api: ZakatApi) => api.requests.filter(({ method, path }) => method === 'POST' && path.endsWith('/pay')).map(({ body }) => body)

describe('the estimate', () => {
  it('says how much, when, and how it is worked out', async () => {
    const view = await openPage(ZAKAT, new ZakatApi())
    expect(textOf(view, 'zakat-hero')).toBe('Your zakat, as an estimate EGP 14,618.75 due on 1 Ramadan 1448, 8 Feb 2027')
    expect(['accounts', 'gold', 'certificate', 'receivables', 'owed', 'total', 'due'].map((name) => line(view, name))).toEqual([
      'Accounts and cash EGP 46,250', 'Gold, 40 g EGP 248,000', 'Savings certificate EGP 300,000', 'Owed to you EGP 3,900', 'You owe now EGP -13,400', 'Counts for zakat EGP 584,750', '2.5% of it EGP 14,618.75',
    ])
    expect(textOf(view, 'nisab')).toBe('Nisab You have more than the least amount for zakat (nisab): 85 g of 21 karat gold, EGP 527,000 today. I paid zakat Pay a part')
    expect(textOf(view, 'zakat-before')).toBe('Before 1447 paid 20 Feb 2026 EGP 12,900')
    expect(view.wrapper.text()).toContain('This is an estimate. Scholars differ on what counts, so ask one you trust.')
    expect(view.has('zakat-private')).toBe(false)
  })

  it('reads in Arabic', async () => {
    const view = await openPage('/app/zakat', new ZakatApi())
    expect(textOf(view, 'zakat-hero')).toMatch(/^زكاتك، تقديرًا.*14,618\.75.*تستحق في 1 رمضان 1448، الموافق 8 فبراير 2027$/)
    expect(line(view, 'gold')).toContain('الذهب، 40 جرامًا')
    expect(textOf(view, 'nisab')).toContain('لديك أكثر من النصاب: 85 جرامًا من ذهب عيار 21، وقيمتها اليوم 527,000 ج.م.')
    expect(textOf(view, 'zakat-before')).toMatch(/1447 دُفعت 20 فبراير 2026/)
  })

  it('goes by the gregorian calendar', async () => {
    const api = new ZakatApi()
    api.profile = { ...data.profile, calendar: 'gregorian' }
    const view = await openPage(ZAKAT, api)
    expect(textOf(view, 'zakat-when')).toBe('due on 8 Feb 2027')
    expect(line(view, 'due')).toContain('2.577% of it')
  })

  it('has nothing to pay below the nisab', async () => {
    const api = new ZakatApi()
    api.estimate = { is_due: false, due: egp(0), zakatable: egp(1_000_000) }
    const view = await openPage(ZAKAT, api)
    expect(textOf(view, 'zakat-hero')).toContain('EGP 0')
    expect(textOf(view, 'nisab')).toContain('So nothing is due.')
    expect(view.has('zakat-paid')).toBe(false)
  })

  it('says when the day has passed', async () => {
    const api = new ZakatApi()
    api.estimate = { due_on: '2026-12-01', due_on_hijri: { year: 1448, month: 6, day: 11, text: 'x' } }
    expect(textOf(await openPage(ZAKAT, api), 'zakat-when')).toBe('was due on 11 Jumada al-Akhirah 1448, 1 Dec 2026')
  })

  it('asks for the day the first time', async () => {
    const api = new ZakatApi()
    api.profile = data.noProfile
    api.calculations = []
    const view = await openPage(ZAKAT, api)
    expect(textOf(view, 'zakat-first')).toContain('Say when your year began')
    expect(view.get('zakat-start').attributes('href')).toBe(SETUP)
    expect([view.has('zakat-when'), view.has('zakat-before'), view.has('zakat-paid')]).toEqual([false, false, true])
  })

  it('says it is only for them, where there are others', async () => {
    const view = await openShared()
    expect(textOf(view, 'zakat-private')).toBe('Only you see your zakat.')
  })

  it('only shows a viewer', async () => {
    const view = await openPage(ZAKAT, zakatViewer())
    expect(['zakat-change', 'zakat-paid', 'zakat-part'].map(view.has)).toEqual([false, false, false])
    expect(view.has('zakat-breakdown')).toBe(true)
  })
  it('is not for who may not see it', async () => {
    const api = new ZakatApi(everyKey.filter((key) => !key.startsWith('zakat.')))
    expect((await openPage(ZAKAT, api)).has('no-access')).toBe(true)
  })

  it('can be tried again', async () => {
    const api = new ZakatApi()
    api.on('GET', '/zakat', () => fail(500, 'server_error'))
    const view = await openPage(ZAKAT, api)
    api.on('GET', '/zakat', () => ok({ data: data.estimate() }))
    await view.retry()
    expect(view.has('zakat-breakdown')).toBe(true)
  })

  it('shows nothing of one workspace in the next', async () => {
    const api = new ZakatApi()
    const view = await openPage(ZAKAT, api)
    api.on('GET', '/zakat', () => fail(500, 'server_error'))
    await toShop()
    expect(view.wrapper.text()).not.toContain('14,618')
  })
})

describe('a year that was kept with nothing due', () => {
  const nothing = data.calculation({ id: ids.now, due: egp(0), zakatable: egp(0), due_on: '2026-12-10' })
  it('follows today, and is calculated again when something is paid', async () => {
    const api = new ZakatApi()
    api.calculations = [nothing, data.lastYear]
    api.estimate = { due_on: '2026-12-10', calculation: nothing }
    const view = await openPage(ZAKAT, api)
    expect(textOf(view, 'zakat-hero')).toContain('14,618.75')
    expect(textOf(view, 'zakat-before')).not.toContain('nothing was due')
    await view.press('zakat-paid')
    await view.account('account', 'Salary')
    await view.submit('zakat-form')
    expect(api.calls('POST', '/zakat/calculate')).toHaveLength(1)
    expect(payments(api)).toHaveLength(1)
  })
})

describe('a year paid by the other calendar', () => {
  it('is shown by the calendar it was calculated with', async () => {
    const api = new ZakatApi()
    const paid = data.calculation({ id: ids.now, due: egp(100_000), payments: [data.payment(ids.payment, 40_000, '2026-12-22')] })
    api.estimate = { calendar: 'gregorian', rate_percent: '2.577', due_on: '2027-02-18', calculation: paid }
    const view = await openPage(ZAKAT, api)
    expect(textOf(view, 'zakat-story')).toBe('You paid EGP 400 of EGP 1,000.')
    expect(line(view, 'due')).toContain('2.5% of it')
    expect(textOf(view, 'zakat-when')).toBe('due on 1 Ramadan 1448, 8 Feb 2027')
  })
})

describe('what is missing for it', () => {
  it('is the price of gold: it can be typed here', async () => {
    const api = new ZakatApi()
    api.estimate = data.withoutNisab
    const view = await openPage(ZAKAT, api)
    expect(textOf(view, 'zakat-hero')).toContain('We cannot work it out yet.')
    expect(textOf(view, 'nisab')).toContain('we do not know the price of gold')
    expect(view.has('zakat-paid')).toBe(false)
    await view.press('nisab-type-price')
    api.estimate = {}
    await view.fill({ price: '6200' })
    await view.submit('price-form')
    expect(textOf(view, 'zakat-hero')).toContain('14,618.75')
    expect(document.activeElement).toBe(view.get('zakat-paid').element)
  })

  it('is the price of silver, for who goes by silver', async () => {
    const api = new ZakatApi()
    api.profile = { ...data.profile, nisab_basis: 'silver' }
    api.estimate = { ...data.withoutNisab, without_price: [] }
    const view = await openPage(ZAKAT, api)
    expect(textOf(view, 'nisab')).toContain('we do not know the price of silver')
    await view.press('nisab-type-price')
    expect(view.wrapper.get('[data-price-of="silver-24"]').attributes('aria-pressed')).toBe('true')
  })

  it('is an exchange rate: nothing can be recorded before it', async () => {
    const api = new ZakatApi()
    api.estimate = { missing_currencies: ['USD'] }
    const view = await openPage(ZAKAT, api)
    expect(textOf(view, 'gap-currency')).toContain('what you have in USD')
    expect([view.has('zakat-paid'), view.has('zakat-blocked')]).toEqual([false, true])
  })
})

describe('paying', () => {
  it('keeps the figures and records all of it, without an amount', async () => {
    const api = new ZakatApi()
    const view = await openPage(ZAKAT, api)
    await view.press('zakat-paid')
    expect(textOf(view, 'zakat-to-pay')).toBe('Your zakat is EGP 14,618.75, as an estimate.')
    expect(view.get('zakat-form').find('[name="amount"]').exists()).toBe(false)
    await view.account('account', 'Salary')
    await view.submit('zakat-form')
    expect(api.calls('POST', '/zakat/calculate')).toHaveLength(1)
    expect(payments(api)).toEqual([{ account_id: ids.bank, occurred_on: '2026-12-22' }])
    expect(view.toasts()).toContain('You paid all of your zakat.')
    expect(textOf(view, 'zakat-hero')).toContain('You paid all of it.')
    expect(view.has('zakat-paid')).toBe(false)
    expect(textOf(view, 'zakat-payments')).toBe('What you paid of it paid 22 Dec 2026')
    expect(textOf(view, 'zakat-before')).not.toContain('1448')
    expect(document.activeElement).toBe(view.get('zakat-change').element)
  })

  it('records a part, and then the rest', async () => {
    const api = new ZakatApi()
    const view = await openPage(ZAKAT, api)
    await view.press('zakat-part')
    await view.account('account', 'Salary')
    await view.fill({ amount: '20000' })
    await view.submit('zakat-form')
    expect(wordsOf(view.dialog())).toContain('That is more than what is left: EGP 14,618.75.')
    await view.fill({ amount: '4618.75' })
    await view.submit('zakat-form')
    expect(payments(api)[0]).toMatchObject({ amount: egp(461_875) })
    expect(textOf(view, 'zakat-hero')).toMatch(/Left of your zakat, as an estimate EGP 10,000 You paid EGP 4,618.75 of EGP 14,618.75/)
    expect(view.has('zakat-kept-on')).toBe(true)
    await view.press('zakat-paid')
    await view.submit('zakat-form')
    expect(api.calls('POST', '/zakat/calculate')).toHaveLength(1)
    expect(payments(api)[1]).not.toHaveProperty('amount')
    expect(textOf(view, 'zakat-story')).toBe('You paid all of it.')
    expect(view.wrapper.findAll('[data-zakat-payment] a')).toHaveLength(3)
  })

  it('asks what left an account in another currency', async () => {
    const api = new ZakatApi()
    const view = await openPage(ZAKAT, api)
    await view.press('zakat-paid')
    await view.account('account', 'Dollars')
    expect(wordsOf(view.dialog())).toContain('This account is in USD')
    await view.submit('zakat-form')
    expect(payments(api)).toHaveLength(0)
    await view.fill({ amount: '300' })
    await view.submit('zakat-form')
    expect(payments(api)).toEqual([{ account_id: '01jacct0000000000000000006', occurred_on: '2026-12-22', amount: { amount: 30_000, currency: 'USD' } }])
  })

  it('says that others see it, when the account is shared', async () => {
    const view = await openShared()
    await view.press('zakat-paid')
    await view.account('account', 'Salary')
    expect(textOf(view, 'zakat-seen')).toContain('the others in the workspace see this payment as an expense')
    await view.account('account', 'Savings')
    expect(view.has('zakat-seen')).toBe(false)
  })
  it('says nothing of others where there are none', async () => {
    const view = await openPage(ZAKAT, new ZakatApi())
    await view.press('zakat-paid')
    await view.account('account', 'Salary')
    expect(view.has('zakat-seen')).toBe(false)
  })

  it('records nothing before somebody saw the new amount', async () => {
    const api = new ZakatApi()
    const view = await openPage(ZAKAT, api)
    await view.press('zakat-paid')
    await view.account('account', 'Salary')
    api.estimate = { due: egp(1_500_000), zakatable: egp(60_000_000) }
    await view.submit('zakat-form')
    expect(payments(api)).toHaveLength(0)
    expect(textOf(view, 'zakat-moved')).toContain('your zakat is EGP 15,000 now. Nothing was recorded yet')
    await view.submit('zakat-form')
    expect(payments(api)).toHaveLength(1)
    expect(isOpen(view)).toBe(false)
  })

  it('is recorded once when the answer got lost', async () => {
    const api = new ZakatApi()
    const view = await openPage(ZAKAT, api)
    await view.press('zakat-part')
    await view.account('account', 'Salary')
    await view.fill({ amount: '100' })
    // The id is made when the figures are kept, so what is lost is the answer to any payment.
    const real = globalThis.fetch
    vi.stubGlobal('fetch', async (...args: Parameters<typeof fetch>) => {
      const answer = await real(...args)
      if (String(args[0]).endsWith('/pay')) throw new TypeError('Failed to fetch')
      return answer
    })
    await view.submit('zakat-form')
    // It is found on the page, so nothing has to be sent again.
    expect(isOpen(view)).toBe(false)
    expect(payments(api)).toHaveLength(1)
    expect(textOf(view, 'zakat-story')).toBe('You paid EGP 100 of EGP 14,618.75.')
  })

  it('says what is known when nobody can tell', async () => {
    const api = new ZakatApi()
    const view = await openPage(ZAKAT, api)
    await view.press('zakat-paid')
    await view.account('account', 'Salary')
    api.on('POST', '/zakat/calculations/*/pay', () => fail(503, 'server_error'))
    await view.submit('zakat-form')
    expect(textOf(view, 'unsure')).toContain('the payment may be recorded')
    expect(view.has('save-as-new')).toBe(true)
  })

  it('waits for an approval, and is not counted yet', async () => {
    const api = new ZakatApi()
    api.asksFirst = true
    const view = await openPage(ZAKAT, api)
    await view.press('zakat-paid')
    await view.account('account', 'Salary')
    await view.submit('zakat-form')
    expect(view.toasts()).toMatch(/approv/i)
    expect(textOf(view, 'zakat-payments')).toContain('waits for an approval')
    expect(view.has('zakat-paid')).toBe(false)
  })

  it.each([
    [409, 'zakat_has_payments', {}, 'Something was paid of this zakat already'],
    [409, 'metal_price_missing', {}, 'The price of gold or silver is not known'],
    [422, 'exchange_rate_missing', { currencies: ['USD'] }, 'There is no exchange rate for USD.'],
  ] as const)('%i %s has its sentence', async (status, code, details, words) => {
    const api = new ZakatApi()
    const view = await openPage(ZAKAT, api)
    await view.press('zakat-paid')
    await view.account('account', 'Salary')
    api.on('POST', '/zakat/calculate', () => fail(status, code, details))
    await view.submit('zakat-form')
    expect(textOf(view, 'form-error')).toContain(words)
  })

  it('pays the rest of a year before', async () => {
    const api = new ZakatApi()
    api.calculations = [data.calculation({ ...data.lastYear, payments: [data.payment(ids.payment, 290_000, '2026-02-20')] })]
    const view = await openPage(ZAKAT, api)
    expect(textOf(view, 'zakat-before')).toContain('EGP 10,000 left Record the rest')
    await view.press('pay-rest')
    expect(textOf(view, 'zakat-to-pay')).toBe('EGP 10,000 is left, as an estimate.')
    await view.account('account', 'Salary')
    await view.submit('zakat-form')
    expect(api.calls('POST', '/zakat/calculate')).toHaveLength(0)
    expect(textOf(view, 'zakat-before')).not.toContain('left')
  })

  it('records nothing in a workspace somebody left meanwhile', async () => {
    const api = new ZakatApi()
    const view = await openPage(ZAKAT, api)
    await view.press('zakat-paid')
    await view.account('account', 'Salary')
    const held = holdAnswers('POST', '/zakat/calculate')
    await view.submit('zakat-form')
    await useWorkspaces().open(shell.ids.shop)
    await settle()
    await held.release()
    expect(payments(api)).toHaveLength(0)
  })
})

describe('what counts', () => {
  it('takes the day the year began by the hijri calendar', async () => {
    const api = new ZakatApi()
    api.profile = data.noProfile
    const view = await openPage(SETUP, api)
    await view.fill({ hijri_day: '1', hijri_month: '9' })
    await view.submit('zakat-profile')
    expect(textOf(view, 'zakat-day-error')).toContain('Choose the day, the month and the year, or none of them.')
    await view.fill({ hijri_year: '1447' })
    expect(textOf(view, 'other-calendar')).toBe('That is 18 Feb 2026.')
    await view.submit('zakat-profile')
    expect(api.calls('PUT', '/zakat/profile')[0]!.body).toEqual({ nisab_basis: 'gold', calendar: 'hijri', hawl_starts_on: '2026-02-18' })
    await arrive(ZAKAT)
    expect(textOf(view, 'zakat-when')).toContain('1 Ramadan 1448')
  })

  it('keeps the day when somebody goes by the other calendar', async () => {
    const api = new ZakatApi()
    const view = await openPage(SETUP, api)
    await view.click(view.wrapper.get('[data-calendar="gregorian"]').element)
    expect(view.field('hawl_starts_on')).toBe('2026-02-18')
    expect(view.wrapper.text()).toContain('2.577%')
    await view.click(view.wrapper.get('[data-nisab="silver"]').element)
    await view.submit('zakat-profile')
    expect(api.calls('PUT', '/zakat/profile')[0]!.body).toEqual({ nisab_basis: 'silver', calendar: 'gregorian' })
  })

  it('refuses a day to come, and one that is not there', async () => {
    const view = await openPage(SETUP, new ZakatApi())
    await view.fill({ hijri_year: '1448', hijri_month: '12' })
    await view.submit('zakat-profile')
    expect(textOf(view, 'zakat-day-error')).toContain('That day is still to come.')
  })

  it('sends only what counts against the usual, and goes back to it', async () => {
    const api = new ZakatApi()
    const view = await openPage(SETUP, api)
    expect(textOf(view, 'zakat-choices')).toMatch(/What you have Salary EGP 45,000.*Car EGP 380,000.*What you owe, taken off Credit card/)
    const box = (id: string) => view.wrapper.get(`[name="${id}"]`)
    expect((box(ids.car).element as HTMLInputElement).checked).toBe(false)
    await box(ids.car).setValue(true)
    await box(ids.hany).setValue(false)
    await view.submit('zakat-profile')
    expect(api.calls('PUT', '/zakat/profile')[0]!.body).toEqual({ choices: [{ type: 'holding', id: ids.car, counts: true }, { type: 'due', id: ids.hany, counts: false }] })
    await arrive(ZAKAT)
    await leave(SETUP)
    await arrive(SETUP)
    await view.press('to-usual')
    expect(view.has('to-usual')).toBe(false)
    await view.submit('zakat-profile')
    expect(api.calls('PUT', '/zakat/profile')[1]!.body).toEqual({ choices: [] })
  })

  it.each([['/en', 'Loan to Omar EGP 3,000 still to come back to you', 'Phone in parts EGP 1,200 to pay by today'], ['', '3,000 ج.م باقية لك', '1,200 ج.م تستحق حتى اليوم']])('has loans and what is paid in parts: %s', async (prefix, lent, owed) => {
    const api = new ZakatApi()
    const view = await openPage(`${prefix}/app/zakat/setup`, api)
    expect(textOf(view, 'zakat-choices')).toContain(lent)
    expect(textOf(view, 'zakat-choices')).toContain(owed)
    await view.wrapper.get(`[name="${ids.phone}"]`).setValue(false)
    await view.submit('zakat-profile')
    expect(api.calls('PUT', '/zakat/profile')[0]!.body).toEqual({ choices: [{ type: 'scheduled_item', id: ids.phone, counts: false }] })
  })

  it('keeps what was said of an account that is empty now', async () => {
    const api = new ZakatApi()
    api.profile = { ...data.profile, choices: data.choices.map((choice) => (choice.id === ids.savings ? { ...choice, amount: egp(0), counts: false } : choice)) }
    const view = await openPage(SETUP, api)
    expect(textOf(view, 'zakat-choices')).toContain('Savings EGP 0')
    await view.wrapper.get(`[name="${ids.car}"]`).setValue(true)
    await view.submit('zakat-profile')
    expect(api.calls('PUT', '/zakat/profile')[0]!.body).toEqual({ choices: [{ type: 'account', id: ids.savings, counts: false }, { type: 'holding', id: ids.car, counts: true }] })
  })

  it('has to be saved again when nobody knows, and asks before it is lost', async () => {
    const view = await openPage(SETUP, new ZakatApi())
    await view.click(view.wrapper.get('[data-nisab="silver"]').element)
    loseAnswers('PUT', '/zakat/profile')
    await view.submit('zakat-profile')
    expect(view.has('zakat-unsure')).toBe(true)
    await leave(ZAKAT)
    expect([isOpen(view), view.path()]).toEqual([true, SETUP])
  })

  it('is not for a viewer', async () => {
    expect((await openPage(SETUP, zakatViewer())).has('no-access')).toBe(true)
  })

  it('reads in Arabic', async () => {
    const view = await openPage('/app/zakat/setup', new ZakatApi())
    expect(view.wrapper.get('[name="hijri_month"]').text()).toContain('رمضان')
    expect(wordsOf(view.get('zakat-profile'))).toMatch(/بالتقويم الهجري.*بالذهب.*ما عندك.*ما عليك، ويُخصم/)
  })
})
