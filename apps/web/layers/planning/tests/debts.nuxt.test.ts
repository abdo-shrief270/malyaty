import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { wordsOf } from '../../budgets/tests/support/words'
import { onPlannedDay } from '../../forecast/tests/support/day'
import { go, holdAnswers, openPage, pause, toShop } from '../../transactions/tests/support/view'
import * as data from './fixtures/debts'
import { debtKeys, DebtsApi } from './support/debts-api'

// The debt plan: the month without debts, what more money and the order change, what each debt does, and what is missing.
isolateTests()
beforeEach(onPlannedDay)
afterEach(() => vi.restoreAllMocks())

const page = '/en/app/debts'
type View = Awaited<ReturnType<typeof openPage>>
const words = (view: View, testId: string) => wordsOf(view.get(testId))
const row = (view: View, id: string) => view.wrapper.get(`[data-debt="${id}"]`)
/** What the API was last asked for. */
const asked = (api: DebtsApi) => Object.fromEntries(api.calls('GET', '/debt-plan').at(-1)!.query)
const type = async (view: View, extra: string) => {
  await view.wrapper.get('[name="extra"]').setValue(extra)
  await pause()
}
const typed = (view: View) => (view.wrapper.get('[name="extra"]').element as HTMLInputElement).value
const choose = (view: View, method: string) => view.click(view.wrapper.get(`[data-method="${method}"]`).element)
const filled = (view: View, id: string) => row(view, id).findAll('.bg-primary').length

describe('the plan', () => {
  it('says when nothing is owed any more, and what more money each month does', async () => {
    const api = new DebtsApi()
    const view = await openPage(page, api)
    expect(view.text('page-title')).toBe('Debt plan')
    expect(words(view, 'debt-head')).toBe('You will owe nothing by June 2028 You owe EGP 31,400 now.')
    await type(view, '1500')
    expect(asked(api)).toEqual({ method: 'avalanche', extra: '150000' })
    expect(words(view, 'debt-head')).toBe('You will owe nothing by July 2027 You owe EGP 31,400 now. With EGP 1,500 more a month, your card is paid by May.')
    expect(words(view, 'debt-interest')).toMatch(/Interest with this plan EGP ?746 Paying only the least EGP ?4,937 You keep EGP ?4,191/)
  })

  it('has a bar for each debt, with the same in words', async () => {
    const view = await openPage(page, new DebtsApi())
    await type(view, '1500')
    expect([data.ids.card, data.ids.hany, data.ids.fridge].map((id) => wordsOf(row(view, id)))).toEqual(['Card, 3% a month done in May', 'Loan from Hany done in May', 'Fridge done in July'])
    expect([filled(view, data.ids.card), filled(view, data.ids.fridge)]).toEqual([5, 7])
    expect(words(view, 'debt-axis')).toBe('January July')
    expect(row(view, data.ids.card).get('a').attributes('href')).toBe(`/en/app/cards/${data.ids.card}`)
  })

  it('has one piece for each bar when there are many months, and says the year', async () => {
    const view = await openPage(page, new DebtsApi().always({ ends_on: '2031-02', debts: [{ ...data.card, ends_on: '2031-02' }, data.fridge] }))
    expect(wordsOf(row(view, data.ids.card))).toBe('Card, 3% a month done in February 2031')
    expect(row(view, data.ids.fridge).get('.bg-primary').attributes('style')).toContain('width: 14%')
    expect(words(view, 'debt-axis')).toBe('January 2027 February 2031')
  })

  it('begins with the smallest when somebody wants that, and the order follows', async () => {
    const api = new DebtsApi()
    const view = await openPage(page, api)
    await type(view, '1500')
    await choose(view, 'snowball')
    await pause()
    expect(asked(api)).toEqual({ method: 'snowball', extra: '150000' })
    expect(view.wrapper.get('[data-method="snowball"]').attributes('aria-pressed')).toBe('true')
    expect(words(view, 'debt-head')).toContain('With EGP 1,500 more a month, Loan from Hany is paid by March.')
    expect(view.wrapper.findAll('[data-debt]').map((one) => one.attributes('data-debt'))).toEqual([data.ids.hany, data.ids.card, data.ids.fridge])
  })

  it('reads in Arabic', async () => {
    const view = await openPage('/app/debts', new DebtsApi())
    await type(view, '١٥٠٠')
    expect(words(view, 'debt-head')).toBe('لن يبقى عليك شيء بحلول يوليو 2027 عليك الآن 31,400 ج.م. ومع 1,500 ج.م إضافية شهريًا تنتهي من البطاقة في مايو.')
    expect(wordsOf(row(view, data.ids.hany))).toBe('سلفة Hany تنتهي في مايو')
    expect(view.wrapper.text()).not.toMatch(/debts\.[a-z]/)
  })
})

describe('what somebody typed', () => {
  it('is there on the next visit, and not in another workspace', async () => {
    const api = new DebtsApi()
    const view = await openPage(page, api)
    await type(view, '1500')
    await choose(view, 'snowball')
    await pause()
    await go('/en/app')
    await go(page)
    expect(typed(view)).toBe('1,500')
    expect(asked(api)).toEqual({ method: 'snowball', extra: '150000' })
    await toShop()
    await go('/en/app')
    await go(page)
    expect(typed(view)).toBe('')
    expect(asked(api)).toEqual({ method: 'avalanche', extra: '0' })
  })

  it('is not asked with when it is no amount, and an empty field is nothing extra', async () => {
    const api = new DebtsApi()
    const view = await openPage(page, api)
    await type(view, 'many')
    await type(view, '-5')
    await type(view, '99999999999999')
    expect(api.calls('GET', '/debt-plan')).toHaveLength(1)
    expect(words(view, 'debt-form')).toContain('too large')
    await type(view, '5')
    expect(asked(api)).toEqual({ method: 'avalanche', extra: '500' })
    await type(view, 'many')
    await type(view, '')
    expect(asked(api)).toEqual({ method: 'avalanche', extra: '0' })
  })

  it('has the answer to what was typed last', async () => {
    const api = new DebtsApi()
    const view = await openPage(page, api)
    const held = holdAnswers('GET', '/debt-plan')
    await type(view, '1500')
    expect(view.get('debt-head').classes()).toContain('opacity-60')
    held.stop()
    await type(view, '')
    await held.release()
    await settle()
    expect(words(view, 'debt-head')).toContain('June 2028')
  })
})

describe('what is in the way', () => {
  it('names a debt that never ends, and tells no sum', async () => {
    const view = await openPage(page, new DebtsApi().always({ ends_on: null, interest: null, interest_of_least: null, kept: null, debts: [{ ...data.card, ends_on: null, problem: 'never_ends' }, data.fridge] }))
    expect(words(view, 'debt-head')).toContain('You owe now EGP')
    expect(words(view, 'debt-stuck')).toContain('Card costs more interest than is paid off')
    expect(words(view, 'debt-interest')).toBe('Interest with this plan It never ends Paying only the least It never ends')
    expect(wordsOf(row(view, data.ids.card))).toContain('does not end like this')
    expect(filled(view, data.ids.card)).toBe(7)
  })

  it('leads to the settings of a card nobody has added the terms of', async () => {
    const view = await openPage(page, new DebtsApi().always({ ends_on: null, interest: data.empty.interest, interest_of_least: data.empty.interest, kept: data.empty.interest, debts: [{ ...data.card, rate: null, ends_on: null, problem: 'no_payment' }] }))
    expect(view.get('set-card').attributes('href')).toBe(`/en/app/cards/${data.ids.card}/settings`)
    expect(view.has('debt-interest')).toBe(false)
    expect(view.has('debt-stuck')).toBe(false)
  })

  it('says so as well when that card has an end, because its interest is in no sum', async () => {
    const cards = [{ ...data.card, rate: null }, { ...data.fridge, record: { type: 'credit_card' as const, id: 'silver' }, kind: 'card' as const, name: 'Silver' }]
    const view = await openPage(page, new DebtsApi().always({ debts: cards }))
    expect(words(view, 'debt-head')).toContain('You will owe nothing by June 2028')
    expect(view.wrapper.findAll('[data-testid="card-without-terms"]').map(wordsOf)).toEqual(['Card', 'Silver'].map((name) => `We do not know what the bank asks for and takes for ${name}, so its interest is not in this plan. Add what the bank agreed on`))
    expect(wordsOf(row(view, data.ids.card))).toBe('Card, interest not known done in May')
  })

  it('has the account of a card where nobody uses the cards', async () => {
    const view = await openPage(page, new DebtsApi(debtKeys.filter((key) => key !== 'credit_cards.view')).always({ debts: [{ ...data.card, rate: null }] }))
    expect(row(view, data.ids.card).get('a').attributes('href')).toBe(`/en/app/accounts/${data.ids.card}`)
    expect(view.has('card-without-terms')).toBe(true)
    expect(view.has('set-card')).toBe(false)
  })

  it('promises no more than the order can do', async () => {
    expect(words(await openPage(page, new DebtsApi()), 'debt-form')).toContain('The most expensive first usually costs you less.')
  })

  it('asks for a day where nobody agreed on one', async () => {
    const view = await openPage(page, new DebtsApi().always({ ends_on: null, debts: [{ ...data.hany, ends_on: null, problem: 'no_payment' }] }))
    expect(words(view, 'debt-stuck')).toContain('Nobody has agreed on a day for Loan from Hany.')
    expect(wordsOf(row(view, data.ids.hany))).toBe('Loan from Hany no day yet')
  })

  it('says what is not in it: a currency without a rate, and what the member may not see', async () => {
    const view = await openPage(page, new DebtsApi(debtKeys.filter((key) => key !== 'dues.view')).always({ debts: [data.card, data.hany], without_rate: [{ record: data.fridge.record, name: 'Visa fees', left: { amount: 20_000, currency: 'AED' } }], leaves_out: ['dues'] }))
    expect(words(view, 'debts-without-rate')).toContain('There is no exchange rate for Visa fees')
    expect(wordsOf(view.wrapper.get('[data-left-out="dues"]'))).toContain('You cannot see what is owed to people here')
    expect(row(view, data.ids.hany).find('a').exists()).toBe(false)
  })
})

describe('the other states', () => {
  it('is good news when nothing is owed', async () => {
    const api = new DebtsApi()
    api.planFor = () => data.empty
    const view = await openPage(page, api)
    expect(words(view, 'no-debts')).toContain('You owe nothing.')
    expect(view.has('debt-form')).toBe(false)
  })

  it('does not say so when something may be hidden', async () => {
    const api = new DebtsApi()
    api.planFor = () => ({ ...data.empty, leaves_out: ['credit_cards'] })
    const view = await openPage(page, api)
    expect(words(view, 'no-debts')).toContain('No debts that you can see.')
  })

  it('waits, fails and is tried again, and what was typed stays', async () => {
    const api = new DebtsApi()
    api.on('GET', '/debt-plan', fail(503, 'server_error'))
    const view = await openPage(page, api)
    expect(view.has('debt-head')).toBe(false)
    const working = new DebtsApi()
    api.on('GET', '/debt-plan', ({ query }) => ({ body: { data: working.planFor('avalanche', Number(query.get('extra'))) } }))
    await view.retry()
    expect(words(view, 'debt-head')).toContain('June 2028')
    api.on('GET', '/debt-plan', fail(503, 'server_error'))
    await type(view, '1500')
    expect(view.has('debt-head')).toBe(false)
    expect(view.has('debt-ends')).toBe(false)
    expect(typed(view)).toBe('1500')
    api.on('GET', '/debt-plan', ({ query }) => ({ body: { data: working.planFor('avalanche', Number(query.get('extra'))) } }))
    await view.retry()
    expect(words(view, 'debt-head')).toContain('July 2027')
    expect(document.activeElement).not.toBe(document.body)
  })

  it('is in the navigation', async () => {
    const view = await openPage(page, new DebtsApi())
    expect(view.wrapper.find('nav a[href="/en/app/debts"]').text()).toContain('Debt plan')
  })

  it('asks for nothing without the right to it', async () => {
    const api = new DebtsApi(debtKeys.filter((key) => key !== 'planning.view'))
    const without = await openPage(page, api)
    expect(without.wrapper.find('nav a[href="/en/app/debts"]').exists()).toBe(false)
    expect(without.has('debt-form')).toBe(false)
    expect(api.calls('GET', '/debt-plan')).toHaveLength(0)
  })
})
