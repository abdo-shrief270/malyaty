import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import * as shell from '../../../tests/fixtures/data'
import { useWorkspaces } from '#imports'
import { arrive, holdAnswers, leave, loseAnswers, onFixtureDay, openPage, type Page } from '../../transactions/tests/support/view'
import { wordsOf } from '../../budgets/tests/support/words'
import * as data from './fixtures/holdings'
import { everyKey, holdingViewer, HoldingsApi } from './support/holdings-api'

// Adding what is owned and changing it, and the page of one thing: its worth over time, its payouts, a new estimate, sold, deleted.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids, egp } = data
const WORTH = '/en/app/worth'
const NEW = `${WORTH}/new`
const one = (id: string) => `${WORTH}/${id}`
const textOf = (view: Page, testId: string) => wordsOf(view.get(testId))
const isOpen = (view: Page) => view.wrapper.find('dialog[open]').exists()
const choose = (view: Page, attribute: string, value: string) => view.click(view.wrapper.get(`[data-${attribute}="${value}"]`).element)
const names = (view: Page) => view.get('holding-form').findAll('input[name], select[name]').map((input) => input.attributes('name'))
const sent = (api: HoldingsApi) => api.calls('POST', '/holdings')[0]!.body
/** A workspace with others in it. */
async function openShared(path: string, api: HoldingsApi): Promise<Page> {
  const view = await openPage(WORTH, api)
  await useWorkspaces().open(shell.ids.shop)
  await leave(path)
  await arrive(path)
  return view
}

describe('something new', () => {
  it('asks only what its kind needs', async () => {
    const view = await openPage(NEW, new HoldingsApi())
    expect(names(view)).toEqual(['name', 'grams', 'paid', 'purchased_on'])
    await choose(view, 'group', 'vehicle')
    expect(names(view)).toEqual(expect.arrayContaining(['name', 'worth', 'paid', 'purchased_on']))
    expect(names(view)).not.toContain('grams')
    await choose(view, 'group', 'savings')
    expect(names(view)).toEqual(expect.arrayContaining(['name', 'paid', 'purchased_on', 'matures_on', 'return_rate', 'payout_frequency']))
    expect(names(view)).not.toContain('payout_amount')
    expect(names(view)).not.toContain('worth')
  })

  it('is gold: its worth follows what is typed', async () => {
    const api = new HoldingsApi()
    const view = await openPage(NEW, api)
    expect(textOf(view, 'worth-today')).toMatch(/Type the weight to see what it is worth.*This is the world price, updated each day\. Shops in Egypt sell above it\./)
    await view.fill({ name: "Mum's necklace", grams: '١٢٫٥', paid: '52000', purchased_on: '2025-03-01' })
    expect(textOf(view, 'worth-today')).toContain('EGP 77,500 12.5 g at EGP 6,200 a gram for 21 karat')
    await choose(view, 'karat', '18')
    expect(textOf(view, 'worth-today')).toContain('EGP 66,428.63')
    await choose(view, 'karat', '21')
    await view.submit('holding-form')
    expect(sent(api)).toEqual({ type: 'gold', name: "Mum's necklace", grams: '12.5', karat: 21, purchase_amount: egp(5_200_000), purchased_on: '2025-03-01', visibility: 'workspace' })
    await arrive(one(api.holdings[0]!.id))
    expect(view.toasts()).toContain('It was added.')
    expect(api.calls('POST', '/transactions')).toHaveLength(0)
  })

  it('takes a price of one\'s own right there', async () => {
    const api = new HoldingsApi()
    const view = await openPage(NEW, api)
    await view.fill({ grams: '10' })
    await view.press('type-price')
    await view.wrapper.get('[data-testid="price-form"] [name="price"]').setValue('7000')
    await view.submit('price-form')
    expect(textOf(view, 'worth-today')).toMatch(/EGP 70,000.*This price was typed in your workspace/)
    expect(view.field('grams')).toBe('10')
  })

  it('is a certificate: what it pays is worked out or typed, and planned', async () => {
    const api = new HoldingsApi()
    const view = await openPage(`${NEW}?type=certificate`, api)
    await view.fill({ name: 'Certificate', paid: '300000', return_rate: '18', purchased_on: '2026-12-01', matures_on: '2029-12-01', payout_frequency: 'monthly' })
    expect(textOf(view, 'pays')).toBe('pays EGP 4,500 each month')
    expect(wordsOf(view.get('holding-form'))).toContain('By the rate it is EGP 4,500.')
    await view.account('account', 'Salary')
    await view.submit('holding-form')
    expect(sent(api)).toEqual({
      type: 'certificate', name: 'Certificate', purchase_amount: egp(30_000_000), purchased_on: '2026-12-01', return_rate: '18', payout_frequency: 'monthly', payout_account_id: ids.bank, matures_on: '2029-12-01', visibility: 'workspace', plan_payouts: true,
    })
  })

  it('pays into a private account: then it is as private, when nobody else is there', async () => {
    const api = new HoldingsApi()
    const view = await openPage(`${NEW}?type=deposit`, api)
    expect(view.has('only-me')).toBe(false)
    await view.fill({ name: 'Deposit', paid: '1000', payout_frequency: 'yearly' })
    await view.account('account', 'Savings')
    await view.submit('holding-form')
    expect(sent(api)).toMatchObject({ type: 'deposit', visibility: 'private', payout_account_id: ids.savings })
  })

  it('is not private for an account that was chosen for another kind', async () => {
    const api = new HoldingsApi()
    const view = await openPage(`${NEW}?type=deposit`, api)
    await view.fill({ payout_frequency: 'yearly' })
    await view.account('account', 'Savings')
    await choose(view, 'group', 'vehicle')
    await view.fill({ name: 'Car', worth: '10' })
    await view.submit('holding-form')
    expect(sent(api)).toEqual({ type: 'vehicle', name: 'Car', worth: egp(1_000), visibility: 'workspace' })
  })

  it('refuses an account in another currency, or one others do not see', async () => {
    const api = new HoldingsApi()
    const view = await openShared(`${NEW}?type=deposit`, api)
    await view.fill({ name: 'Deposit', paid: '1000', payout_frequency: 'yearly' })
    await view.account('account', 'Dollars')
    expect(wordsOf(view.get('holding-form'))).toContain('Choose an account in EGP.')
    await view.account('account', 'Savings')
    expect(wordsOf(view.get('holding-form'))).toContain('This account is private')
    await view.click(view.get('only-me').get('button').element)
    await view.submit('holding-form')
    expect(sent(api)).toMatchObject({ visibility: 'private', payout_account_id: ids.savings })
  })

  it('is a car in another currency, private among others', async () => {
    const api = new HoldingsApi()
    const view = await openShared(`${NEW}?type=vehicle`, api)
    await view.fill({ name: 'Car', worth: '10000' })
    await view.click(view.get('only-me').get('button').element)
    expect(textOf(view, 'worth-today')).toContain('EGP 10,000')
    await view.submit('holding-form')
    expect(sent(api)).toEqual({ type: 'vehicle', name: 'Car', worth: egp(1_000_000), visibility: 'private' })
  })

  it('says what is missing and where', async () => {
    const api = new HoldingsApi()
    const view = await openPage(NEW, api)
    await view.fill({ grams: '1.23456', purchased_on: '2027-01-01' })
    await view.submit('holding-form')
    expect(textOf(view, 'holding-form')).toMatch(/Write a name for it.*Type the weight as a number.*That day is still to come/)
    expect((document.activeElement as HTMLInputElement).name).toBe('name')
    expect(api.calls('POST', '/holdings')).toHaveLength(0)
  })

  it('wants the last day of what pays at the end, and a later one than the first', async () => {
    const view = await openPage(`${NEW}?type=certificate`, new HoldingsApi())
    await view.fill({ name: 'x', paid: '10', payout_frequency: 'at_end' })
    await view.submit('holding-form')
    expect(textOf(view, 'holding-form')).toContain('Choose the day it ends')
    await view.fill({ matures_on: '2026-12-01' })
    expect(textOf(view, 'holding-form')).toContain('Choose today or a later day.')
  })

  it('is added once when the answer got lost', async () => {
    const api = new HoldingsApi()
    const view = await openPage(`${NEW}?type=property`, api)
    await view.fill({ name: 'Flat', worth: '500000' })
    const lost = loseAnswers('POST', '/holdings')
    await view.submit('holding-form')
    expect(textOf(view, 'holding-form')).toContain('so it may be added')
    lost.stop()
    await view.submit('holding-form')
    await arrive(one(api.holdings[0]!.id))
    expect(api.holdings.filter((holding) => holding.name === 'Flat')).toHaveLength(1)
  })

  it('shows what the API has against it', async () => {
    const api = new HoldingsApi()
    api.on('POST', '/holdings', () => fail(409, 'holdings_limit_reached'))
    const view = await openPage(NEW, api)
    await view.fill({ name: 'x', grams: '1' })
    await view.submit('holding-form')
    expect(textOf(view, 'form-error')).toContain('You have added 500 things')
  })

  it('asks before what is typed is lost', async () => {
    const view = await openPage(NEW, new HoldingsApi())
    await view.fill({ name: 'Ring' })
    await leave(WORTH)
    expect([isOpen(view), view.path()]).toEqual([true, NEW])
  })

  it('is not for a viewer', async () => {
    expect((await openPage(NEW, holdingViewer())).has('no-access')).toBe(true)
  })

  it('reads in Arabic', async () => {
    const view = await openPage('/app/worth/new', new HoldingsApi())
    await view.fill({ grams: '12.5' })
    expect(textOf(view, 'worth-today')).toContain('77,500')
    expect(textOf(view, 'worth-today')).toContain('12.5 جرامًا بسعر 6,200 ج.م لجرام عيار 21')
    expect(textOf(view, 'holding-form')).toMatch(/الوزن بالجرام.*العيار.*كم دفعت؟.*متى؟.*أضفه ليس الآن/)
  })
})

describe('one thing', () => {
  it('has its worth, what was paid, and every estimate', async () => {
    const view = await openPage(one(ids.car), new HoldingsApi())
    expect(textOf(view, 'holding-hero')).toBe('Worth today EGP 380,000 your estimate, Oct 2026')
    expect(textOf(view, 'holding-tiles')).toBe('You paid EGP 450,000 Yours since 1 Jun 2024')
    expect(view.wrapper.findAll('[data-valuation-id]').map((row) => wordsOf(row))).toEqual(['10 Oct 2026 EGP 380,000', '2 Apr 2026 EGP 400,000', '20 Oct 2025 EGP 420,000'])
    expect(view.get('worth-plot').attributes('aria-valuetext')).toBe('10 Oct 2026: EGP 380,000')
    expect(view.has('payouts')).toBe(false)
  })

  it('takes a new estimate', async () => {
    const api = new HoldingsApi()
    const view = await openPage(one(ids.car), api)
    await view.press('holding-value')
    await view.fill({ amount: '390000' })
    await view.submit('value-form')
    expect(api.calls('POST', `/holdings/${ids.car}/valuations`)[0]!.body).toEqual({ amount: egp(39_000_000), valued_on: data.today })
    expect(textOf(view, 'holding-hero')).toContain('EGP 390,000 your estimate, Dec 2026')
    expect(view.wrapper.findAll('[data-valuation-id]')).toHaveLength(4)
    expect(document.activeElement).toBe(view.get('holding-value').element)
  })

  it('notes an estimate once when the answer got lost, and refuses a day before it was there', async () => {
    const api = new HoldingsApi()
    const view = await openPage(one(ids.car), api)
    await view.press('holding-value')
    await view.fill({ amount: '390000', valued_on: '2024-05-01' })
    await view.submit('value-form')
    expect(wordsOf(view.dialog())).toContain('That is before it was yours.')
    await view.fill({ valued_on: data.today })
    const lost = loseAnswers('POST', `/holdings/${ids.car}/valuations`)
    await view.submit('value-form')
    expect(wordsOf(view.dialog())).toContain('does not note it twice')
    lost.stop()
    await view.submit('value-form')
    expect(isOpen(view)).toBe(false)
    expect(api.valuations[ids.car]).toHaveLength(4)
  })

  it('is gold: no estimate, but the price and how it went since it was bought', async () => {
    const api = new HoldingsApi()
    const view = await openPage(one(ids.gold), api)
    expect([view.has('holding-value'), view.has('valuations')]).toEqual([false, false])
    expect(textOf(view, 'gold-price')).toMatch(/40 g at EGP 6,200 a gram for 21 karat EGP 48,000 more than what was paid This is the world price/)
    await view.press('type-price')
    await view.fill({ price: '6500' })
    await view.submit('price-form')
    expect(textOf(view, 'holding-hero')).toContain('EGP 260,000')
    await view.press('type-price')
    await view.press('price-take-away')
    expect(api.calls('PUT', '/metal-prices/override').at(-1)!.body).toMatchObject({ price_per_gram: null })
    expect(textOf(view, 'holding-hero')).toContain('EGP 248,000')
  })

  it('is sold: put away with its day, and brought back', async () => {
    const api = new HoldingsApi()
    const view = await openPage(one(ids.car), api)
    await view.press('holding-end')
    await view.fill({ ended_on: '2026-12-20' })
    await view.submit('end-form')
    expect(api.calls('PATCH', `/holdings/${ids.car}`)[0]!.body).toEqual({ is_archived: true, ended_on: '2026-12-20' })
    expect(textOf(view, 'holding-ended')).toContain('Sold or ended on 20 Dec 2026.')
    expect(view.get('note-income').attributes('href')).toBe('/en/app/transactions/new?type=income')
    expect(document.activeElement).not.toBe(document.body)
    await view.press('holding-restore')
    expect(api.calls('PATCH', `/holdings/${ids.car}`)[1]!.body).toEqual({ is_archived: false })
    expect(view.has('holding-ended')).toBe(false)
    expect(document.activeElement).toBe(view.get('holding-end').element)
  })

  it('is sold even when the answer got lost', async () => {
    const api = new HoldingsApi()
    const view = await openPage(one(ids.car), api)
    await view.press('holding-end')
    loseAnswers('PATCH', `/holdings/${ids.car}`)
    await view.submit('end-form')
    expect(isOpen(view)).toBe(false)
    expect(view.has('holding-ended')).toBe(true)
  })

  it('has nothing to press for a viewer', async () => {
    const view = await openPage(one(ids.car), holdingViewer())
    expect(['holding-value', 'holding-end', 'holding-edit'].map(view.has)).toEqual([false, false, false])
  })

  it('may be gone, or not for everybody', async () => {
    expect(wordsOf((await openPage(one('01jhad00000000000000000099'), new HoldingsApi())).wrapper)).toContain('This is not here any more.')
  })
  it('is not for who may not see it', async () => {
    expect((await openPage(one(ids.car), new HoldingsApi(['transactions.view']))).has('no-access')).toBe(true)
  })

  it('shows nothing that arrives after somebody left the workspace', async () => {
    const api = new HoldingsApi()
    const view = await openPage(one(ids.car), api)
    await view.press('holding-value')
    await view.fill({ amount: '1' })
    const held = holdAnswers('POST', `/holdings/${ids.car}/valuations`)
    await view.submit('value-form')
    await useWorkspaces().open(shell.ids.shop)
    await settle()
    await held.release()
    expect(view.wrapper.text()).not.toContain('The estimate was saved.')
  })
})

describe('what a certificate pays', () => {
  const with_ = (payout: Parameters<typeof data.holdingOf>[0]['payout'], more: Partial<typeof data.certificate> = {}) => {
    const api = new HoldingsApi()
    api.holdings = [data.holdingOf({ ...data.certificate, ...more, payout })]
    return api
  }
  const account = { id: ids.bank, name: 'Salary' }

  it('is planned, and leads to the plan', async () => {
    const view = await openPage(one(ids.certificate), new HoldingsApi())
    expect(textOf(view, 'payouts')).toMatch(/Each month EGP 4,500 Next on 1 Jan 2027 Into Salary Ends on 1 Mar 2028 Each payout stands among what is to come/)
    expect(view.get('to-plan').attributes('href')).toMatch(/^\/en\/app\/scheduled\/01jhad/)
  })

  it('can be planned here', async () => {
    const api = with_({ frequency: 'monthly', account, status: 'not_planned' })
    const view = await openPage(one(ids.certificate), api)
    await view.press('plan-payouts')
    expect(api.calls('PATCH', `/holdings/${ids.certificate}`)[0]!.body).toEqual({ plan_payouts: true })
    expect(view.toasts()).toContain('The payouts are planned.')
    expect(document.activeElement).toBe(view.get('to-plan').element)
  })

  it('needs "Repeating" switched on', async () => {
    const view = await openPage(one(ids.certificate), with_({ frequency: 'monthly', account, status: 'module_off' }))
    expect(textOf(view, 'payouts')).toContain('switch on "Repeating" in the features')
    expect(view.get('to-features').attributes('href')).toBe('/en/app/settings/features')
  })

  it.each([
    ['the rate', with_({ frequency: 'monthly', account }, { return_rate: null }), 'Type the yearly rate'],
    ['the account', with_({ frequency: 'monthly' }), 'Choose the account'],
    ['a day', with_({ frequency: 'monthly', account, next_on: null }, { purchased_on: null, matures_on: null }), 'Say when it started'],
  ])('says that %s is missing', async (_name, api, words) => {
    const view = await openPage(one(ids.certificate), api)
    expect(textOf(view, 'payouts')).toContain(words)
    expect(view.get('complete').attributes('href')).toBe(`${one(ids.certificate)}/edit`)
  })

  it('is over when its last day has passed: nothing is left to complete or to plan', async () => {
    const view = await openPage(one(ids.certificate), with_({ frequency: 'monthly', account, status: 'planned' }, { matures_on: '2026-12-01' }))
    expect(textOf(view, 'payouts')).toContain('It has ended, so nothing more is paid. If you got your money back, choose "Sold or gone".')
    expect(['to-plan', 'plan-payouts', 'complete', 'holding-end'].map(view.has)).toEqual([false, false, false, true])
  })
  it('is over when nobody said what it paid', async () => {
    const view = await openPage(one(ids.certificate), with_(null, { matures_on: '2026-12-01' }))
    expect(textOf(view, 'payouts')).toContain('It has ended')
    expect(view.has('complete')).toBe(false)
  })

  it.each([['/en', 'the account it pays into is shared now. Choose one of your private accounts'], ['', 'أصبح مشتركًا. اختر حسابًا خاصًا بك']])('is not planned into an account that was shared: %s', async (prefix, words) => {
    const view = await openPage(`${prefix}/app/worth/${ids.certificate}`, with_({ frequency: 'monthly', account }, { visibility: 'private' }))
    expect(textOf(view, 'payouts')).toContain(words)
    expect(view.has('complete')).toBe(true)
  })
  it('is not planned more than ten years ahead', async () => {
    const api = with_({ frequency: 'at_end', account }, { matures_on: '2040-01-01' })
    api.holdings = api.holdings.map((holding) => ({ ...holding, payout: { ...holding.payout!, status: 'incomplete' } }))
    const view = await openPage(one(ids.certificate), api)
    expect(textOf(view, 'payouts')).toContain('more than ten years away')
    expect(view.has('complete')).toBe(false)
  })

  it('says it when a role may not change what is planned', async () => {
    const api = with_({ frequency: 'monthly', account, status: 'not_planned' })
    const view = await openPage(one(ids.certificate), api)
    api.on('PATCH', '/holdings/*', () => fail(403, 'forbidden'))
    await view.press('plan-payouts')
    expect(view.get('payouts').find('[role="alert"]').exists()).toBe(true)
  })

  it('has no button for a viewer', async () => {
    const api = holdingViewer('scheduled.view')
    api.holdings = [{ ...data.holdingOf({ ...data.certificate, payout: { frequency: 'monthly', account, status: 'not_planned' } }), can: data.nothing }]
    const view = await openPage(one(ids.certificate), api)
    expect(textOf(view, 'payouts')).toContain('The payouts are not among what is to come.')
    expect(view.get('payouts').find('button').exists()).toBe(false)
  })
})

describe('a change', () => {
  it('sends only what is different', async () => {
    const api = new HoldingsApi()
    const view = await openPage(`${one(ids.certificate)}/edit`, api)
    expect([view.field('name'), view.field('return_rate'), view.accountName('account')]).toEqual(['Savings certificate', '18', expect.stringContaining('Salary')])
    await view.fill({ return_rate: '19.5' })
    await view.submit('holding-form')
    expect(api.calls('PATCH', `/holdings/${ids.certificate}`)[0]!.body).toEqual({ return_rate: '19.5' })
    await arrive(one(ids.certificate))
  })

  it('plans the payouts once what was missing is there', async () => {
    const api = new HoldingsApi()
    api.holdings = [data.holdingOf({ ...data.certificate, payout: { frequency: 'monthly' } })]
    const view = await openPage(`${one(ids.certificate)}/edit`, api)
    await view.account('account', 'Salary')
    await view.submit('holding-form')
    expect(api.calls('PATCH', `/holdings/${ids.certificate}`)[0]!.body).toEqual({ payout_account_id: ids.bank, plan_payouts: true })
    await arrive(one(ids.certificate))
    expect(view.has('to-plan')).toBe(true)
  })

  it('asks for no worth: that is an estimate of its own', async () => {
    const view = await openPage(`${one(ids.car)}/edit`, new HoldingsApi())
    expect(names(view)).not.toContain('worth')
    expect(textOf(view, 'worth-today')).toMatch(/EGP 380,000.*write a new estimate on its page/)
  })

  it('has to be saved again when nobody knows', async () => {
    const api = new HoldingsApi()
    const view = await openPage(`${one(ids.car)}/edit`, api)
    await view.fill({ name: 'Old car' })
    api.on('PATCH', '/holdings/*', () => fail(503, 'server_error'))
    await view.submit('holding-form')
    expect(view.has('holding-unsure')).toBe(true)
    expect(view.field('name')).toBe('Old car')
  })

  it('is over when it was saved though its answer got lost', async () => {
    const view = await openPage(`${one(ids.car)}/edit`, new HoldingsApi())
    await view.fill({ name: 'Old car' })
    loseAnswers('PATCH', `/holdings/${ids.car}`)
    await view.submit('holding-form')
    await arrive(one(ids.car))
    expect(view.wrapper.get('h1').text()).toBe('Old car')
  })

  it('deletes what was added by mistake, after asking', async () => {
    const api = new HoldingsApi()
    const view = await openPage(`${one(ids.car)}/edit`, api)
    await view.press('holding-delete')
    expect(wordsOf(view.dialog())).toMatch(/Delete "Car"\?.*it leaves every past day too/)
    await view.inDialog('confirm')
    await arrive(WORTH)
    expect(api.holdings.some((holding) => holding.id === ids.car)).toBe(false)
  })

  it('is not for who may only look', async () => {
    const view = await openPage(`${one(ids.car)}/edit`, holdingViewer())
    expect([view.has('no-change'), view.has('holding-form'), view.has('holding-delete')]).toEqual([true, false, false])
  })

  it('asks about zakat only where there is zakat', async () => {
    const without = await openPage(`${one(ids.car)}/edit`, new HoldingsApi(everyKey))
    expect(without.has('for-zakat')).toBe(false)
  })
  it('counts it for zakat or not', async () => {
    const api = new HoldingsApi([...everyKey, 'zakat.view'])
    const view = await openPage(`${one(ids.car)}/edit`, api)
    await view.click(view.get('for-zakat').get('button').element)
    await view.submit('holding-form')
    expect(api.calls('PATCH', `/holdings/${ids.car}`)[0]!.body).toEqual({ is_zakatable: true })
  })
})
