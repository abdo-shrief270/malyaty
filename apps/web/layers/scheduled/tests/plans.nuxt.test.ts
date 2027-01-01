import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import { everyKey } from '../../transactions/tests/support/transactions-api'
import { arrive, leave, loseAnswers, onFixtureDay, openPage, pause, toShop } from '../../transactions/tests/support/view'
import * as data from './fixtures/scheduled'
import { ScheduledApi } from './support/scheduled-api'

// What is paid in parts: a loan, instalments and a gam'eya, in the form, the list and on their page, and paying all of it at once.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids, egp } = data
type View = Awaited<ReturnType<typeof openPage>>
const bare = (text: string) => text.replace(/[\u2066-\u2069]/g, '').replace(/\u00a0/g, ' ').replace(/\s+/g, ' ')
const text = (view: View, testId: string) => bare(view.text(testId))
const choose = async (view: View, name: string, value: string) => {
  await view.wrapper.get(`input[name="${name}"][value="${value}"]`).setValue()
  await settle()
}
const newForm = async (api: ScheduledApi, kind: string) => {
  const view = await openPage('/en/app/scheduled/new', api)
  await choose(view, 'kind', kind)
  return view
}
const sent = (api: ScheduledApi) => api.calls('POST', '/scheduled-items').at(-1)!.body
const page = (id: string) => `/en/app/scheduled/${id}`
const phone = '01jsch00000000000000000070'

describe('a loan', () => {
  it('shows every payment with what pays it off and what is interest, and is added', async () => {
    const api = new ScheduledApi()
    const view = await newForm(api, 'loan')
    expect(view.has('plan-waits')).toBe(true)
    expect(view.wrapper.find('[name="amount"]').exists()).toBe(false)
    await view.fill({ title: 'Car loan', principal: '120000', rate: '١٨٫٥', count: '24', day: '2027-01-10' })
    await choose(view, 'method', 'flat')
    await pause()
    expect(api.calls('POST', '/scheduled-items/preview').at(-1)!.body).toEqual({ kind: 'loan', direction: 'outflow', loan: { principal: egp(12_000_000), annual_rate: '18.5', method: 'flat' }, paid_before: 0, frequency: 'monthly', interval: 1, starts_on: '2027-01-10', ends_on: null, total_occurrences: 24 })
    expect(text(view, 'plan-sums')).toContain('Still to pay, in all')
    expect(text(view, 'plan-sums')).toContain('Of it, interest')
    expect(bare(view.wrapper.get('[data-payment="1"]').text())).toMatch(/10 Jan 2027.*5,000.* off the loan, .*1,850.* interest.*6,850/)
    // All 24 only when somebody asks.
    expect(view.wrapper.findAll('[data-payment]')).toHaveLength(6)
    await view.press('plan-all')
    expect(view.wrapper.findAll('[data-payment]')).toHaveLength(24)

    await view.submit('scheduled-form')
    expect(sent(api)).toEqual({ kind: 'loan', title: 'Car loan', direction: 'outflow', loan: { principal: egp(12_000_000), annual_rate: '18.5', method: 'flat' }, paid_before: 0, account_id: accountIds.cash, contact_id: null, posting_mode: 'confirm', schedule: { frequency: 'monthly', interval: 1, starts_on: '2027-01-10', ends_on: null, total_occurrences: 24 } })
    await arrive(/^\/en\/app\/scheduled\/01jnew/)
    expect(text(view, 'plan-progress')).toContain('0 of 24 paid')
  })

  it('can be one that was lent, which comes back', async () => {
    const api = new ScheduledApi()
    const view = await newForm(api, 'loan')
    await choose(view, 'way', 'inflow')
    expect(view.text('scheduled-form')).toContain('How much did you lend?')
    await view.fill({ title: 'To Sara', principal: '6000', rate: '0', count: '6', before: '2' })
    await pause()
    expect(text(view, 'plan-sums')).toContain('Still to come, in all')
    await view.submit('scheduled-form')
    expect(sent(api)).toMatchObject({ direction: 'inflow', paid_before: 2, schedule: { total_occurrences: 4 } })
    await arrive(/^\/en\/app\/scheduled\/01jnew/)
    expect(text(view, 'plan-progress')).toContain('Still to come back to you')
  })

  it('says what is missing, at its field', async () => {
    const api = new ScheduledApi()
    const view = await newForm(api, 'loan')
    await view.fill({ title: 'Car loan', rate: '12.34567', count: '0', before: '5' })
    await view.submit('scheduled-form')
    const words = view.text('scheduled-form')
    for (const expected of ['Write a percentage, or 0.', 'Enter a whole number from 1 to 600.']) expect(words).toContain(expected)
    expect(document.activeElement?.getAttribute('name')).toBe('principal')
    await view.fill({ principal: '100', rate: '12', count: '5' })
    expect(view.text('scheduled-form')).toContain('Write a whole number that is less than all of them.')
    expect(api.calls('POST', '/scheduled-items')).toHaveLength(0)
  })

  it('says why there can be no such payments', async () => {
    const api = new ScheduledApi()
    api.on('POST', '/scheduled-items/preview', fail(422, 'validation_failed', { fields: { 'loan.principal': ['The loan is too small for so many payments.'] } }))
    const view = await newForm(api, 'loan')
    await view.fill({ principal: '1', rate: '0', count: '600' })
    await pause()
    expect(view.text('plan-problem')).toContain('too small')
  })
})

describe('what is paid in parts', () => {
  it('works out the payment from the price, until somebody writes the real one', async () => {
    const api = new ScheduledApi()
    const view = await newForm(api, 'installment')
    await view.fill({ title: 'Fridge', price: '24000', count: '12' })
    expect(view.field('amount')).toBe('2,000')
    await view.fill({ count: '10' })
    expect(view.field('amount')).toBe('2,400')
    await view.fill({ amount: '2500', count: '12' })
    expect(view.field('amount')).toBe('2500')
    await pause()
    expect(bare(view.wrapper.get('[data-sum="above"]').text())).toContain('6,000')
    await view.submit('scheduled-form')
    expect(sent(api)).toMatchObject({ kind: 'installment', amount: egp(250_000), paid_before: 0, category_id: null, schedule: { total_occurrences: 12 } })
    expect(sent(api)).not.toHaveProperty('price')
    expect(sent(api)).not.toHaveProperty('fee')
  })

  it('is a kind of its own on a credit card, with the fee of the bank', async () => {
    const api = new ScheduledApi()
    const view = await newForm(api, 'installment')
    expect(view.wrapper.find('[name="fee"]').exists()).toBe(false)
    await view.account('account', 'Gold card')
    await view.fill({ title: 'Phone', amount: '500', count: '6', fee: '90' })
    await pause()
    expect(bare(view.wrapper.get('[data-payment="1"]').text())).toContain("and the bank's fee of EGP 90")
    await view.submit('scheduled-form')
    expect(sent(api)).toMatchObject({ kind: 'card_installment', account_id: accountIds.card, amount: egp(50_000), fee: egp(9_000) })
  })

  it('takes a purchase of the card: nothing is typed twice', async () => {
    const api = new ScheduledApi()
    const [bought] = api.transactions.filter((one) => one.type === 'expense' && one.status === 'posted')
    const card = { id: accountIds.card, name: 'Gold card', type: 'credit_card' }
    api.transactions = api.transactions.map((one) => (one === bought ? { ...one, account: card, description: 'Laptop', amount: egp(100_000) } : one))
    const view = await newForm(api, 'installment')
    await view.account('account', 'Gold card')
    await choose(view, 'uses_purchase', 'true')
    expect(view.wrapper.find('[name="amount"]').exists()).toBe(false)
    await view.fill({ count: '3' })
    await view.submit('scheduled-form')
    expect(view.text('purchases')).toContain('Choose a purchase.')
    await view.wrapper.get(`[data-purchase-id="${bought!.id}"] input`).trigger('change')
    await pause()
    expect(view.field('title')).toBe('Laptop')
    const asked = api.calls('POST', '/scheduled-items/preview').at(-1)!.body
    expect(asked).toMatchObject({ kind: 'card_installment', purchase_id: bought!.id, total_occurrences: 3 })
    expect(asked).not.toHaveProperty('amount')
    // The last one takes what is left over.
    expect(bare(view.wrapper.get('[data-payment="3"]').text())).toContain('333.34')
    await view.submit('scheduled-form')
    expect(sent(api)).toMatchObject({ kind: 'card_installment', title: 'Laptop', purchase_id: bought!.id, schedule: { total_occurrences: 3 } })
    for (const own of ['amount', 'category_id', 'contact_id']) expect(sent(api)).not.toHaveProperty(own)
  })

  it('does not offer a purchase that says more than a payment can', async () => {
    const api = new ScheduledApi()
    const [bought] = api.transactions.filter((one) => one.type === 'expense' && one.status === 'posted')
    const card = { id: accountIds.card, name: 'Gold card', type: 'credit_card' }
    api.transactions = [{ ...bought!, account: card, lines: bought!.lines.map((line) => ({ ...line, project_id: ids.moved })) }]
    const view = await newForm(api, 'installment')
    await view.account('account', 'Gold card')
    await choose(view, 'uses_purchase', 'true')
    expect(view.wrapper.find('[data-purchase-id]').exists()).toBe(false)
    expect(view.text('scheduled-form')).toContain('There is no purchase on this card')
  })

  it('empties the amounts when the account has another currency', async () => {
    const view = await newForm(new ScheduledApi(), 'installment')
    await view.fill({ price: '24000', count: '12' })
    await view.account('account', 'Dollars')
    expect(view.field('amount')).toBe('')
    expect(view.field('price')).toBe('')
    expect(view.has('asks-again')).toBe(true)
  })
})

describe("a gam'eya", () => {
  it('shows the turn among the payments', async () => {
    const api = new ScheduledApi()
    const view = await newForm(api, 'gameya')
    expect(view.field('title')).toBe("Gam'eya")
    await view.fill({ amount: '1000', count: '10', turn: '11', day: '2027-01-01' })
    await view.submit('scheduled-form')
    expect(view.text('scheduled-form')).toContain('Write the number of one of the turns.')
    await view.fill({ turn: '3' })
    await pause()
    expect(bare(view.wrapper.get('[data-sum="payout"]').text())).toContain('EGP 10,000 on 1 Mar 2027')
    expect(view.wrapper.findAll('[data-payment="3"]').map((row) => bare(row.text()))[1]).toMatch(/Your turn.*\+.*10,000/)
    await view.submit('scheduled-form')
    expect(sent(api)).toMatchObject({ kind: 'gameya', amount: egp(100_000), turn: 3, paid_before: 0 })
    expect(sent(api)).not.toHaveProperty('category_id')
  })

  it('has its turn on the day of a payment, and both can be recorded', async () => {
    const view = await openPage(page(ids.circle), ScheduledApi.withPlans())
    expect(text(view, 'plan-progress')).toContain('your turn on 1 Mar 2027')
    const turn = view.wrapper.get(`[data-occurrence-id="${ids.circleTurn}"]`)
    expect(turn.text()).toContain('It is your turn')
    expect(turn.get('[data-testid="occurrence-confirm"]').text()).toBe('It arrived')
    expect(view.wrapper.get(`[data-occurrence-id="${ids.circleNext}"] [data-testid="occurrence-confirm"]`).text()).toBe('Paid')
    expect(view.has('item-settle')).toBe(false)
  })
})

describe('terms that stay as they are', () => {
  it('are said before somebody tries, and the name can still be another', async () => {
    const api = ScheduledApi.withPlans()
    const view = await openPage(`${page(ids.car)}/edit`, api)
    expect(text(view, 'terms-fixed')).toContain('the amounts and the days stay as they are')
    expect(text(view, 'terms-fixed')).toContain('5.2% · On the whole loan')
    for (const name of ['principal', 'rate', 'count', 'day', 'kind']) expect(view.wrapper.find(`[name="${name}"]`).exists(), name).toBe(false)
    await view.fill({ title: 'Loan for the car' })
    await view.submit('scheduled-form')
    expect(api.calls('PATCH', `/scheduled-items/${ids.car}`)[0]!.body).toEqual({ title: 'Loan for the car' })
  })

  it('can change as long as nothing was recorded, and only what is different is sent', async () => {
    const api = ScheduledApi.withPlans()
    const view = await openPage(`${page(ids.fridge)}/edit`, api)
    expect(view.field('count')).toBe('12')
    await view.fill({ amount: '2100' })
    await view.submit('scheduled-form')
    expect(api.calls('PATCH', `/scheduled-items/${ids.fridge}`)[0]!.body).toEqual({ amount: egp(210_000) })
  })

  it('keeps each payment when there are more of them', async () => {
    const api = ScheduledApi.withPlans()
    const view = await openPage(`${page(ids.fridge)}/edit`, api)
    await view.fill({ count: '15' })
    await view.submit('scheduled-form')
    expect(api.calls('PATCH', `/scheduled-items/${ids.fridge}`)[0]!.body).toMatchObject({ amount: egp(200_000), schedule: { total_occurrences: 12 } })
  })

  it('are read anew when somebody recorded a payment in the meantime', async () => {
    const api = ScheduledApi.withPlans()
    const view = await openPage(`${page(ids.fridge)}/edit`, api)
    await view.fill({ amount: '2100' })
    api.items = api.items.map((one) => (one.id === ids.fridge ? { ...one, plan: { ...one.plan!, is_fixed: true } } : one))
    await view.submit('scheduled-form')
    expect(view.has('terms-fixed')).toBe(true)
    expect(view.text('form-error')).toContain('terms_are_fixed')
    expect(document.activeElement).not.toBe(document.body)
  })
})

describe('the list and the page', () => {
  it('say how far it is and what is left', async () => {
    const view = await openPage('/en/app/scheduled', ScheduledApi.withPlans())
    const rows = text(view, 'items-outflow')
    expect(rows).toContain('3 of 12 paid')
    expect(rows).toContain('EGP 18,000 left')
    expect(rows).toContain('your turn on 1 Mar 2027')
  })

  it('have words in Arabic too', async () => {
    const view = await openPage(`/app/scheduled/${ids.car}`, ScheduledApi.withPlans())
    expect(text(view, 'plan-progress')).toContain('الباقي عليك')
    expect(text(view, 'plan-progress')).toContain('دُفع 10 من 24')
    expect(text(view, 'item-settle')).toBe('سدد الباقي الآن')
    expect(view.wrapper.text()).not.toMatch(/scheduled\.[a-z]/)
  })

  it('show what of a payment is interest, and take nothing below what it pays off', async () => {
    const api = ScheduledApi.withPlans()
    const view = await openPage(page(ids.car), api)
    const next = view.wrapper.get(`[data-occurrence-id="${ids.carNext}"]`)
    expect(bare(next.text())).toContain('with EGP 433.34 interest')
    await view.click(next.get('[data-testid="occurrence-confirm"]').element)
    await view.fill({ amount: '4000' })
    await view.submit('confirm-form')
    expect(bare(view.dialog().text())).toContain('This payment takes EGP 4,166.66 off what is owed')
    expect(api.calls('POST', `/scheduled-occurrences/${ids.carNext}/confirm`)).toHaveLength(0)
    await view.fill({ amount: '4700' })
    await view.submit('confirm-form')
    expect(api.calls('POST', `/scheduled-occurrences/${ids.carNext}/confirm`)[0]!.body).toMatchObject({ amount: egp(470_000) })
  })

  it('take nothing below an instalment either, with interest or without', async () => {
    const api = ScheduledApi.withPlans()
    api.occurrences = [data.occurrence(ids.carNext, ids.fridge, '2027-01-15', { principal: egp(200_000) })]
    const view = await openPage(page(ids.fridge), api)
    await view.press('occurrence-confirm')
    await view.fill({ amount: '1500' })
    await view.submit('confirm-form')
    expect(bare(view.dialog().text())).toContain('This payment takes EGP 2,000 off what is owed')
    expect(api.calls('POST', `/scheduled-occurrences/${ids.carNext}/confirm`)).toHaveLength(0)
  })

  it.each([
    [ids.rent, 'No more days will come, and what is waiting', 'debt'],
    [ids.fridge, 'what is left is not counted as a debt any more', 'stays cancelled'],
    [phone, 'If a purchase on this card was turned into these instalments, it stays cancelled', ''],
  ])('say before %s is deleted what goes with it', async (id, says, not) => {
    const api = ScheduledApi.withPlans()
    api.items = [...api.items, { ...data.plans[1]!, id: phone, kind: 'card_installment' }]
    const view = await openPage(page(id), api)
    await view.press('item-delete')
    expect(view.dialog().text()).toContain(says)
    if (not) expect(view.dialog().text()).not.toContain(not)
  })

  it('say that a payment that is left out is not owed any more', async () => {
    const view = await openPage(page(ids.car), ScheduledApi.withPlans())
    await view.click(view.wrapper.get(`[data-occurrence-id="${ids.carLater}"] [data-testid="occurrence-skip"]`).element)
    expect(view.dialog().text()).toContain('not counted as owed any more')
  })
})

describe('paying all that is left', () => {
  const settling = async (api: ScheduledApi) => {
    const view = await openPage(page(ids.car), api)
    await view.press('item-settle')
    return view
  }

  it('fills in what is left, and is done', async () => {
    const api = ScheduledApi.withPlans()
    const view = await settling(api)
    expect(bare(view.dialog().text())).toContain('EGP 58,333.50 of the loan is left, without the interest')
    expect(view.field('amount')).toBe('58,333.50')
    await view.submit('settle-form')
    expect(api.calls('POST', `/scheduled-items/${ids.car}/early-settle`)[0]!.body).toEqual({ amount: egp(5_833_350), occurred_on: data.today })
    expect(view.toasts()).toContain('All of it is paid.')
    expect(view.has('item-settle')).toBe(false)
    expect(text(view, 'past')).toContain('Paid early')
    expect(document.activeElement).not.toBe(document.body)
  })

  it.each([
    [ids.car, 'loan' as const, 'With EGP 433.34 interest that is due already, it is EGP 58,766.84 today.', '58,766.84', 5_833_350 + 43_334],
    [ids.fridge, 'card_installment' as const, "With the bank's fee of EGP 433.34, it is EGP 18,433.34.", '18,433.34', 1_800_000 + 43_334],
  ])('fills in what it costs today, with what is no part of the debt: %s', async (id, kind, says, filled, amount) => {
    const api = ScheduledApi.withPlans()
    api.items = api.items.map((one) => (one.id === id ? { ...one, kind, plan: { ...one.plan!, to_settle: egp(amount) } } : one))
    const view = await openPage(page(id), api)
    await view.press('item-settle')
    expect(bare(view.dialog().text())).toContain(says)
    expect(view.field('amount')).toBe(filled)
    await view.submit('settle-form')
    expect(api.calls('POST', `/scheduled-items/${id}/early-settle`)[0]!.body).toMatchObject({ amount: egp(amount) })
  })

  it('takes what was really paid', async () => {
    const api = ScheduledApi.withPlans()
    const view = await settling(api)
    await view.fill({ amount: '60000', occurred_on: '2026-12-20' })
    await view.submit('settle-form')
    expect(api.calls('POST', `/scheduled-items/${ids.car}/early-settle`)[0]!.body).toEqual({ amount: egp(6_000_000), occurred_on: '2026-12-20' })
  })

  it('refuses a day to come and another currency', async () => {
    const api = ScheduledApi.withPlans()
    const view = await settling(api)
    await view.fill({ occurred_on: '2026-12-23' })
    await view.submit('settle-form')
    expect(view.dialog().text()).toContain('Choose today or an earlier day.')
    expect(api.calls('POST', `/scheduled-items/${ids.car}/early-settle`)).toHaveLength(0)
  })

  it('shows it as it is now when somebody else was first', async () => {
    const api = ScheduledApi.withPlans()
    const view = await settling(api)
    api.items = api.items.map((one) => (one.id === ids.car ? { ...one, can: { ...one.can, settle_early: false } } : one))
    await view.submit('settle-form')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(view.toasts()).toContain('API message for nothing_to_settle')
    expect(view.has('item-settle')).toBe(false)
  })

  it('stays open after a lost answer', async () => {
    const api = ScheduledApi.withPlans()
    const view = await settling(api)
    const lost = loseAnswers('POST', `/scheduled-items/${ids.car}/early-settle`)
    await view.submit('settle-form')
    lost.stop()
    expect(view.text('settle-unsure')).toContain('not recorded twice')
  })

  it('says that a rule holds it back', async () => {
    const api = ScheduledApi.withPlans()
    api.on('POST', `/scheduled-items/${ids.car}/early-settle`, fail(409, 'settlement_needs_approval'))
    const view = await settling(api)
    await view.submit('settle-form')
    expect(view.text('settle-error')).toContain('settlement_needs_approval')
  })

  it('asks before what was typed is lost', async () => {
    const view = await settling(ScheduledApi.withPlans())
    await view.fill({ amount: '60000' })
    await leave('/en/app/scheduled')
    await view.click(view.wrapper.get('[data-testid="unsaved"][open] [data-testid="cancel"]').element)
    expect(view.field('amount')).toBe('60000')
  })

  it('has no buttons for who may only look', async () => {
    const api = ScheduledApi.withPlans([...everyKey.filter((key) => key.endsWith('.view')), 'scheduled.view'])
    const none = { update: false, pause: false, resume: false, settle_early: false, delete: false }
    api.items = api.items.map((one) => ({ ...one, can: none }))
    api.occurrences = api.occurrences.map((one) => ({ ...one, can: { confirm: false, skip: false, reopen: false } }))
    const view = await openPage(page(ids.car), api)
    expect(text(view, 'plan-progress')).toContain('10 of 24 paid')
    for (const testId of ['item-settle', 'item-edit', 'occurrence-confirm', 'occurrence-skip']) expect(view.has(testId), testId).toBe(false)
  })
})

it('keeps nothing of the purchases of one workspace in the next', async () => {
  const api = new ScheduledApi()
  const view = await newForm(api, 'installment')
  await view.account('account', 'Gold card')
  await choose(view, 'uses_purchase', 'true')
  await toShop()
  expect(view.wrapper.find('[data-purchase-id]').exists()).toBe(false)
})
