import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { onFixtureDay, openPage, toShop, type Page } from '../../transactions/tests/support/view'
import { wordsOf } from '../../budgets/tests/support/words'
import * as data from './fixtures/holdings'
import { everyKey, holdingViewer, HoldingsApi } from './support/holdings-api'

// What somebody owns less what they owe: the total, the line, the two lists, what is left out, and the widget of the home page.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids, egp } = data
const WORTH = '/en/app/worth'
const textOf = (view: Page, testId: string) => wordsOf(view.get(testId))
const lines = (view: Page, card: 'owns' | 'owes') => view.get(card).findAll('li').map((line) => [wordsOf(line), line.find('a').exists() ? line.get('a').attributes('href') : null])

describe('the page', () => {
  it('says what all of it comes to, and how that was a year ago', async () => {
    const view = await openPage(WORTH, new HoldingsApi())
    expect(textOf(view, 'net-worth')).toBe('All you own, less what you owe EGP 942,850 EGP 31,200 more than a year ago')
  })

  it('has every line of what is owned and owed, each leading to its record', async () => {
    const view = await openPage(WORTH, new HoldingsApi())
    expect(textOf(view, 'owns')).toContain('EGP 974,250')
    expect(lines(view, 'owns')).toEqual([
      ['Car your estimate, Oct 2026 EGP 380,000', `${WORTH}/${ids.car}`],
      ['Savings certificate pays EGP 4,500 each month, until 2028 EGP 300,000', `${WORTH}/${ids.certificate}`],
      ["Gold 40 g, 21 karat, at today's price, EGP 6,200 a gram EGP 248,000", `${WORTH}/${ids.gold}`],
      ['Accounts and cash 4 accounts EGP 46,250', '/en/app/accounts'],
    ])
    expect(lines(view, 'owes')).toEqual([
      ['Fridge in instalments The corner shop, 9 payments left, due 5 Jan 2027 EGP 18,000', `/en/app/scheduled/${ids.fridge}`],
      ['Credit card due 25 Jan 2027 EGP 8,400', `/en/app/accounts/${ids.card}`],
      ['Loan from Hany by 1 Mar 2027 EGP 5,000', `/en/app/dues/${ids.hany}`],
    ])
  })

  it('reads in Arabic', async () => {
    const view = await openPage('/app/worth', new HoldingsApi())
    expect(textOf(view, 'net-worth')).toMatch(/^كل ما تملكه بعد خصم ما عليك.*942,850.*أكثر بـ 31,200 ج\.م من العام الماضي$/)
    expect(textOf(view, 'owns')).toMatch(/تقديرك، أكتوبر 2026.*عائدها 4,500 ج\.م شهريًا، حتى 2028.*40 جرامًا، عيار 21، بسعر اليوم، 6,200 ج\.م للجرام.*4 حسابات/)
    expect(textOf(view, 'owes')).toMatch(/بقي 9 أقساط، تستحق 5 يناير 2027.*تستحق 25 يناير 2027.*قبل 1 مارس 2027/)
  })

  it('puts more of a kind together, and leads to them', async () => {
    const api = new HoldingsApi()
    api.holdings = [...data.holdings, data.holdingOf({ id: ids.necklace, type: 'gold', name: 'Necklace', grams: '12.5', karat: 21 })]
    const view = await openPage(WORTH, api)
    expect(lines(view, 'owns')).toContainEqual(['Gold 2 things EGP 325,500', `${WORTH}/list?type=gold`])
  })

  it('leads nowhere from what has no page here', async () => {
    const api = new HoldingsApi(everyKey.filter((key) => !key.startsWith('dues.') && !key.startsWith('scheduled.')))
    api.netWorth = { owes: [data.owes[0]!, data.owedToModule, data.owedToMore], owns: [data.netWorthOf([]).owns[0]!] }
    const view = await openPage(WORTH, api)
    expect(lines(view, 'owes').map(([, to]) => to)).toEqual([null, null, null])
    expect(textOf(view, 'owes')).toContain('3 more the smaller ones together')
  })

  it('says a fall, and nothing when there is no year to look back on', async () => {
    const api = new HoldingsApi()
    api.netWorth = { change: { amount: egp(-500_000), since: '2025-12-22' } }
    expect(textOf(await openPage(WORTH, api), 'net-worth-change')).toBe('EGP 5,000 less than a year ago')
  })
  it('says nothing of a year that is not there', async () => {
    const api = new HoldingsApi()
    api.netWorth = { change: null }
    expect((await openPage(WORTH, api)).has('net-worth-change')).toBe(false)
  })

  it('leads to the first thing when there is nothing', async () => {
    const api = new HoldingsApi()
    api.netWorth = { owns: [], owes: [], assets: egp(0), liabilities: egp(0), net: egp(0), change: null }
    const view = await openPage(WORTH, api)
    expect(view.get('empty-state').get('a').attributes('href')).toBe(`${WORTH}/new`)
  })

  it('has nothing to press for a viewer, and is not for who may not see it', async () => {
    const view = await openPage(WORTH, holdingViewer())
    expect([view.has('add-holding'), view.has('to-zakat'), view.has('owns')]).toEqual([false, false, true])
  })
  it('is not for who may not see it', async () => {
    const api = new HoldingsApi(['transactions.view'])
    expect((await openPage(WORTH, api)).has('no-access')).toBe(true)
    expect(api.calls('GET', '/net-worth')).toHaveLength(0)
  })

  it('can be tried again', async () => {
    const api = new HoldingsApi()
    api.on('GET', '/net-worth', () => fail(500, 'server_error'))
    const view = await openPage(WORTH, api)
    api.on('GET', '/net-worth', () => ok({ data: data.netWorthOf(data.holdings) }))
    await view.retry()
    expect(view.has('owns')).toBe(true)
  })

  it('shows nothing of one workspace in the next', async () => {
    const api = new HoldingsApi()
    const view = await openPage(WORTH, api)
    api.holdings = []
    await toShop()
    expect(view.wrapper.text()).not.toContain('certificate')
  })
})

describe('the line over a year', () => {
  it('ends in the last amount, in thousands', async () => {
    const view = await openPage(WORTH, new HoldingsApi())
    expect([textOf(view, 'worth-chart-unit'), textOf(view, 'worth-chart-last')]).toEqual(['EGP, thousands', '942,850'])
    expect(view.get('worth-plot').attributes('aria-valuetext')).toBe('22 Dec 2026: EGP 942,850')
  })

  it('goes from month to month with the keys', async () => {
    const view = await openPage(WORTH, new HoldingsApi())
    const plot = view.get('worth-plot')
    await plot.trigger('keydown', { key: 'ArrowLeft' })
    expect(textOf(view, 'worth-chart-shown')).toBe('EGP 939,000 22 Nov 2026 You own EGP 970,900 You owe EGP 31,900')
    await plot.trigger('keydown', { key: 'Home' })
    expect(plot.attributes('aria-valuetext')).toBe('22 Dec 2025: EGP 911,650')
    await plot.trigger('keydown', { key: 'ArrowLeft' })
    expect(plot.attributes('aria-valuenow')).toBe('1')
    await plot.trigger('keydown', { key: 'Escape' })
    expect(view.has('worth-chart-shown')).toBe(false)
  })

  it('follows the pointer', async () => {
    const view = await openPage(WORTH, new HoldingsApi())
    const plot = view.get('worth-plot')
    vi.spyOn(plot.element, 'getBoundingClientRect').mockReturnValue({ left: 100, width: 200 } as DOMRect)
    await plot.trigger('pointermove', { clientX: 102 })
    expect(textOf(view, 'worth-chart-shown')).toContain('22 Dec 2025')
    await plot.trigger('pointerleave', { pointerType: 'mouse' })
    expect(view.has('worth-chart-shown')).toBe(false)
  })

  it('is a table too, the latest month first', async () => {
    const view = await openPage(WORTH, new HoldingsApi())
    await view.press('as-table')
    const rows = view.get('net-worth-history').findAll('tbody tr')
    expect(rows).toHaveLength(13)
    expect(wordsOf(rows[0]!)).toBe('Day 22 Dec 2026 You own EGP 974,250 You owe EGP 31,400 Left EGP 942,850')
  })

  it('says which gold is not in it', async () => {
    const api = new HoldingsApi()
    api.netWorth = { without_price: [{ id: ids.gold, name: 'Gold' }] }
    expect(textOf(await openPage(WORTH, api), 'history-without-price')).toBe('Not counted, because the price of gold is not known: Gold.')
  })

  it('waits for the second month', async () => {
    const api = new HoldingsApi()
    api.on('GET', '/net-worth/history', () => ok({ data: data.points.slice(-1), meta: { currency: 'EGP', missing_currencies: [], without_price: [] } }))
    expect(textOf(await openPage(WORTH, api), 'net-worth-history')).toContain('The line starts once there are a few months to show.')
  })
})

describe('what is left out', () => {
  const unpriced = () => {
    const api = new HoldingsApi()
    api.prices = data.unknownPrices()
    api.holdings = data.holdings.map((holding) => (holding.type === 'gold' ? data.holdingOf({ ...holding, payout: null }, api.prices) : holding))
    return api
  }
  it('is gold without a price, which is typed right there', async () => {
    const api = unpriced()
    const view = await openPage(WORTH, api)
    expect(textOf(view, 'gap-price')).toContain('the price of gold is not known: Gold.')
    await view.press('gap-type-price')
    expect(textOf(view, 'price-known')).toBe('No price is known yet. Type the one you know.')
    expect(wordsOf(view.dialog())).toContain('Shops in Egypt sell above it')
    await view.fill({ price: '6300' })
    await view.submit('price-form')
    expect(api.calls('PUT', '/metal-prices/override')[0]!.body).toEqual({ metal: 'gold', karat: 21, price_on: data.today, price_per_gram: egp(630_000) })
    expect(view.has('gap-price')).toBe(false)
    expect(textOf(view, 'owns')).toContain('EGP 252,000')
    expect(document.activeElement).toBe(view.get('add-holding').element)
  })

  it('is a currency without a rate, and what a role does not show', async () => {
    const api = new HoldingsApi()
    api.netWorth = { missing_currencies: ['USD'], leaves_out: ['dues'] }
    const view = await openPage(WORTH, api)
    expect(textOf(view, 'gap-currency')).toContain('no exchange rate: what you have in USD.')
    expect(view.get('gap-type-rate').attributes('href')).toBe('/en/app/settings/exchange-rates')
    expect(view.wrapper.get('[data-left-out="dues"]').text()).toContain('Your role does not show you what is owed')
  })

  it.each([['/en/app/worth', 'Your role does not show you loans and what is paid in parts'], ['/app/worth', 'دورك لا يعرض لك القروض والأقساط']])('is loans and instalments a role does not show: %s', async (path, words) => {
    const api = new HoldingsApi()
    api.netWorth = { leaves_out: ['scheduled'] }
    const view = await openPage(path, api)
    expect(view.wrapper.get('[data-left-out="scheduled"]').text()).toContain(words)
  })

  it('is for somebody else to type when it is not theirs', async () => {
    const api = holdingViewer()
    api.netWorth = { without_price: [{ id: ids.gold, name: 'Gold' }], missing_currencies: ['USD'] }
    const view = await openPage(WORTH, api)
    expect([view.has('gap-type-price'), view.has('gap-type-rate')]).toEqual([false, false])
    expect(textOf(view, 'worth-gaps')).toMatch(/Ask the owner to type the price of gold.*Ask the owner to type an exchange rate/)
  })
})

describe('the widget of the home page', () => {
  it('says that gold is not counted, also when there is nothing else', async () => {
    const api = new HoldingsApi()
    api.netWorth = { net: egp(0), assets: egp(0), liabilities: egp(0), change: null, without_price: [{ id: ids.gold, name: 'Gold' }] }
    const view = await openPage('/en/app', api)
    await vi.waitFor(() => expect(view.has('net-worth-widget')).toBe(true))
    await settle()
    expect(textOf(view, 'widget-without-price')).toBe('Not counted, because the price of gold is not known: Gold.')
  })
  it('has the total and leads to the page', async () => {
    const view = await openPage('/en/app', new HoldingsApi())
    await vi.waitFor(() => expect(view.has('net-worth-widget')).toBe(true))
    await settle()
    expect(textOf(view, 'net-worth-widget')).toMatch(/What you own See all All you own, less what you owe EGP 942,850 EGP 31,200 more than a year ago/)
    expect(view.get('see-worth').attributes('href')).toBe(WORTH)
  })
})

describe('the lists', () => {
  it('has those of a kind', async () => {
    const view = await openPage(`${WORTH}/list?type=vehicle`, new HoldingsApi())
    expect(view.wrapper.findAll('[data-holding-id]').map((row) => row.attributes('data-holding-id'))).toEqual([ids.car])
    expect(view.wrapper.get('h1').text()).toBe('Cars')
  })
  it('has what has come to its end', async () => {
    const api = new HoldingsApi()
    api.holdings = [data.holdingOf({ ...data.certificate, matures_on: '2026-12-01', payout: { frequency: 'monthly', account: { id: ids.bank, name: 'Salary' } } })]
    expect(textOf(await openPage(`${WORTH}/list`, api), 'holdings')).toContain('its time ended 1 Dec 2026')
  })
  it('has what was sold', async () => {
    const view = await openPage(`${WORTH}/list?show=archived`, new HoldingsApi())
    expect(textOf(view, 'holdings')).toBe('Bike ended 1 Aug 2026 EGP 9,000')
  })
  it('says when there is none', async () => {
    const view = await openPage(`${WORTH}/list?type=deposit`, new HoldingsApi())
    expect(view.wrapper.text()).toContain('There is nothing here.')
  })
})
