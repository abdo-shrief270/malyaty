import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import { ids as categoryIds } from '../../categories/tests/fixtures/categories'
import { ids as txn } from '../../transactions/tests/fixtures/transactions'
import { arrive, go, holdAnswers, leave, loseAnswers, onFixtureDay, openPage, pause, toShop } from '../../transactions/tests/support/view'
import { everyKey } from '../../transactions/tests/support/transactions-api'
import * as data from './fixtures/contacts'
import { SettleApi } from './support/settle-api'

// Paying what is owed, by recording it or with a transaction that is there, and the payments of a due.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids } = data
const page = (id: string) => `/en/app/dues/${id}`
const payPage = (id: string) => `${page(id)}/pay`
const sent = (api: SettleApi, id: string) => api.calls('POST', `/dues/${id}/settle`)
const keyOf = (request: { headers: Record<string, string> } | undefined) => request?.headers['idempotency-key']
const bare = (text: string) => text.replace(/[⁦-⁩]/g, '')
const onScreen = (view: Awaited<ReturnType<typeof openPage>>, testId: string) => bare(view.text(testId))
const isShown = (element: Element) => (element as HTMLElement).style.display !== 'none'

describe('the way to it', () => {
  it('is on the page and in the list, in the words of the direction', async () => {
    const api = new SettleApi()
    const one = await openPage(page(ids.dinner), api)
    expect(one.text('due-pay')).toBe('They paid you')
    expect(one.get('due-pay').attributes('href')).toBe(payPage(ids.dinner))
    await go('/en/app/dues')
    const row = one.wrapper.get(`[data-due-id="${ids.dinner}"] [data-testid="row-pay"]`)
    expect(row.text()).toBe('They paid you')
    expect(bare(row.attributes('aria-label')!)).toBe('They paid you: Dinner on Thursday')
    await one.press('direction-payable')
    expect(one.wrapper.get(`[data-due-id="${ids.paper}"] [data-testid="row-pay"]`).text()).toBe('You paid')
  })

  it('is on the page of the contact too', async () => {
    const view = await openPage(`/en/app/contacts/${ids.ahmed}`, new SettleApi())
    expect(view.wrapper.get(`[data-due-id="${ids.dinner}"] [data-testid="row-pay"]`).attributes('href')).toBe(payPage(ids.dinner))
  })

  it('is there only where the API lets somebody pay', async () => {
    const api = new SettleApi()
    api.contactsApi.dues = api.contactsApi.dues.map((due) => ({ ...due, can: { ...due.can, settle: false } }))
    const view = await openPage('/en/app/dues', api)
    expect(view.has('dues')).toBe(true)
    expect(view.has('row-pay')).toBe(false)
    await go(page(ids.dinner))
    expect(view.has('due')).toBe(true)
    expect(view.has('due-pay')).toBe(false)
    await go(payPage(ids.dinner))
    expect(view.text('no-payment')).toContain('You may not record a payment')
    expect(view.has('payment-form')).toBe(false)
  })

  it.each([
    [ids.settled, 'paid in full'],
    [ids.forgiven, 'is cancelled'],
  ])('says why nothing can be paid of %s', async (id, words) => {
    const view = await openPage(payPage(id), new SettleApi())
    expect(view.text('no-payment')).toContain(words)
    expect(view.get('to-due').attributes('href')).toBe(page(id))
  })

  it('says when all that is left waits already', async () => {
    const api = new SettleApi()
    api.contactsApi.pay(api.due(ids.dinner), [data.payment('01jpay00000000000000000001', data.egp(45050), { status: 'pending' })])
    const view = await openPage(payPage(ids.dinner), api)
    expect(view.text('no-payment')).toContain('waiting to be counted already')
  })

  it('needs an account to record in', async () => {
    const api = new SettleApi()
    api.accounts = []
    const view = await openPage(payPage(ids.dinner), api)
    expect(view.text('no-account')).toContain('First add an account')
  })

  it('is closed without the right to see money owed', async () => {
    const closed = await openPage(payPage(ids.dinner), new SettleApi(everyKey))
    expect(closed.has('payment-form')).toBe(false)
  })

  it('says when it is gone', async () => {
    const gone = await openPage(payPage('01jnothing0000000000000001'), new SettleApi())
    expect(gone.text('gone')).toContain('This amount is not here any more.')
  })
})

describe('recording a payment', () => {
  it('starts with all that is left, in the account used last, and settles it', async () => {
    const api = new SettleApi()
    const view = await openPage(payPage(ids.kitchen), api)
    expect(view.text('page-title')).toBe('They paid you')
    expect(onScreen(view, 'payment-left')).toMatch(/منى عادل still has to pay you.*7,500/)
    expect(view.field('amount')).toBe('7,500')
    expect(view.accountName('account')).toBe('Pocket')
    expect(view.field('occurred_on')).toBe('2026-12-22')
    expect(view.text('stays')).toBe('Nothing stays owed after this.')
    await view.submit('payment-form')
    expect(sent(api, ids.kitchen)[0]?.body).toEqual({ account_id: accountIds.cash, amount: data.egp(750000), occurred_on: '2026-12-22', status: 'posted' })
    expect(keyOf(sent(api, ids.kitchen)[0])).toBeTruthy()
    await arrive(page(ids.kitchen))
    expect(bare(view.toasts())).toMatch(/7,500.* is recorded\. Nothing is owed any more\./)
    expect(view.text('due-status')).toContain('Paid in full')
    expect(view.wrapper.findAll('[data-payment-id]')).toHaveLength(2)
  })

  it('takes a part, and says at once what stays', async () => {
    const api = new SettleApi()
    const view = await openPage(payPage(ids.dinner), api)
    const balances = api.calls('GET', '/accounts').length
    await view.fill({ amount: '100.25', description: 'Half of it' })
    expect(onScreen(view, 'stays')).toMatch(/350\.25 stays owed/)
    await view.pick(view.wrapper.get('[data-testid="category-picker"]').element, 'Salary')
    await view.submit('payment-form')
    expect(sent(api, ids.dinner)[0]?.body).toMatchObject({ amount: data.egp(10025), description: 'Half of it', category_id: categoryIds.salary })
    await arrive(page(ids.dinner))
    expect(bare(view.toasts())).toMatch(/100\.25 is recorded\. .*350\.25 is still owed\./)
    expect(view.text('due-paid')).toContain('100.25')
    expect(view.text('due-left')).toContain('350.25')
    // The balances everybody shows are asked for again.
    expect(api.calls('GET', '/accounts').length).toBeGreaterThan(balances)
  })

  it.each(['loan', 'shared_expense'] as const)('asks for no category when a %s is paid back, and says what that is', async (kind) => {
    const api = new SettleApi()
    const due = api.due(ids.dinner)
    api.contactsApi.dues = api.contactsApi.dues.map((item) => (item === due ? { ...due, kind } : item))
    const view = await openPage(payPage(ids.dinner), api)
    expect(view.has('category-picker')).toBe(false)
    expect(view.text('payment-apart')).toBe('It is not counted as income.')
    await view.submit('payment-form')
    expect(sent(api, ids.dinner)[0]?.body).not.toHaveProperty('category_id')
  })

  it('counts what stays from all that is owed, and names what waits, before and after', async () => {
    const api = new SettleApi()
    api.contactsApi.pay(api.due(ids.dinner), [data.payment('01jpay00000000000000000001', data.egp(10000), { status: 'pending' })])
    const view = await openPage(payPage(ids.dinner), api)
    expect(onScreen(view, 'payment-left')).toMatch(/still has to pay you.*450\.50.*100 of it is waiting to be counted, so you can record up to .*350\.50 now\./)
    await view.fill({ amount: '50' })
    expect(onScreen(view, 'stays')).toMatch(/^EGP.400\.50 stays owed after this, and EGP.100 of it is waiting to be counted\.$/)
    // All that can be paid now: the waiting part is owed until it counts.
    await view.fill({ amount: '350.50' })
    expect(onScreen(view, 'stays')).toMatch(/^EGP.100 stays owed after this, and all of it is waiting to be counted\.$/)
    await view.fill({ amount: '50' })
    await view.submit('payment-form')
    await arrive(page(ids.dinner))
    expect(bare(view.toasts())).toMatch(/50 is recorded\. EGP.400\.50 is still owed, and EGP.100 of it is waiting to be counted\./)
    expect(onScreen(view, 'due-remaining')).toContain('400.50')
    // What waits is owed, but cannot be paid again.
    expect(onScreen(view, 'due-left')).toMatch(/^Left to pay.*300\.50/)
  })

  it('refuses more than is left before it is sent', async () => {
    const api = new SettleApi()
    const view = await openPage(payPage(ids.dinner), api)
    await view.fill({ amount: '450.51' })
    expect(bare(view.text('payment-form'))).toMatch(/Only .*450\.50 is left to pay\./)
    expect(view.text('stays')).toBe('')
    await view.submit('payment-form')
    expect(document.activeElement?.getAttribute('name')).toBe('amount')
    await view.fill({ amount: '0' })
    await view.submit('payment-form')
    expect(view.text('payment-form')).toContain('more than zero')
    expect(sent(api, ids.dinner)).toHaveLength(0)
  })

  it('asks for what moved in an account of another currency', async () => {
    const api = new SettleApi()
    const view = await openPage(payPage(ids.dinner), api)
    await view.account('account', 'Dollars')
    expect(view.wrapper.get('[data-field="account"]').text()).toContain('USD')
    await view.submit('payment-form')
    expect(document.activeElement?.getAttribute('name')).toBe('paid')
    expect(sent(api, ids.dinner)).toHaveLength(0)
    await view.fill({ paid: '9.01' })
    expect(view.has('unit-cost')).toBe(true)
    await view.submit('payment-form')
    expect(sent(api, ids.dinner)[0]?.body).toEqual({ account_id: accountIds.dollars, amount: data.egp(45050), paid: data.usd(901), occurred_on: '2026-12-22', status: 'posted' })
  })

  it('starts with an account in the currency of the amount, and takes what moved out again with the account', async () => {
    const view = await openPage(payPage(ids.website), new SettleApi())
    expect(view.accountName('account')).toBe('Dollars')
    await view.account('account', 'Pocket')
    await view.fill({ paid: '45000' })
    await view.account('account', 'Dollars')
    expect(view.wrapper.find('[name="paid"]').exists()).toBe(false)
  })

  it.each(['amount', 'paid'])('says what is wrong when %s is no number, also while the field has the focus', async (name) => {
    const api = new SettleApi()
    const view = await openPage(payPage(ids.dinner), api)
    if (name === 'paid') await view.account('account', 'Dollars')
    const field = view.wrapper.get(`form [name="${name}"]`)
    ;(field.element as HTMLInputElement).focus()
    await view.fill({ [name]: 'abc' })
    await view.submit('payment-form')
    expect(sent(api, ids.dinner)).toHaveLength(0)
    expect(field.attributes('aria-invalid')).toBe('true')
    expect(view.text('payment-form')).toContain('Write a number')
    expect(document.activeElement).toBe(field.element)
  })

  it('forgets what was wrong with a field that went away', async () => {
    const api = new SettleApi()
    const view = await openPage(payPage(ids.dinner), api)
    await view.account('account', 'Dollars')
    await view.fill({ paid: 'abc' })
    await view.account('account', 'Pocket')
    await view.account('account', 'Dollars')
    expect(view.field('paid')).toBe('')
    // Empty, it is asked for; with an amount it is sent.
    await view.submit('payment-form')
    expect(view.text('payment-form')).toContain('Write the amount.')
    expect(document.activeElement?.getAttribute('name')).toBe('paid')
    await view.fill({ paid: '9.01' })
    await view.submit('payment-form')
    expect(sent(api, ids.dinner)[0]?.body).toMatchObject({ paid: data.usd(901) })
  })

  it('keeps one of a day to come as planned', async () => {
    const api = new SettleApi()
    const view = await openPage(payPage(ids.dinner), api)
    await view.fill({ occurred_on: '2026-12-30' })
    expect(view.text('ahead')).toContain('stays owed until you record it')
    expect(onScreen(view, 'stays')).toMatch(/^EGP.450\.50 stays owed after this, and all of it is waiting to be counted\.$/)
    expect(view.text('payment-save')).toBe('Keep it as planned')
    await view.submit('payment-form')
    expect(sent(api, ids.dinner)[0]?.body).toMatchObject({ occurred_on: '2026-12-30', status: 'pending' })
    await arrive(page(ids.dinner))
    expect(bare(view.toasts())).toMatch(/kept as planned\. It counts when you record it\. EGP.450\.50 is still owed, and all of it is waiting/)
    expect(view.text('due-waiting')).toContain('450.50')
    expect(view.has('due-paid')).toBe(false)
    expect(view.wrapper.get('[data-payment-id] [data-status]').text()).toBe('Waiting')
  })

  it('says that one waits for an approval', async () => {
    const api = new SettleApi()
    api.needsApproval = true
    const view = await openPage(payPage(ids.dinner), api)
    await view.submit('payment-form')
    await arrive(page(ids.dinner))
    expect(bare(view.toasts())).toMatch(/It waits for approval before it counts\. EGP.450\.50 is still owed/)
  })

  it('says before it is saved what others see of a private account', async () => {
    const api = new SettleApi()
    api.capabilities[shell.ids.personal]!.limits.members = { used: 2, limit: 5, period: null }
    const view = await openPage(payPage(ids.paper), api)
    expect(view.has('private-payment')).toBe(false)
    await view.account('account', 'Savings')
    expect(view.text('private-payment')).toContain('will see the amount and the day, and nothing about the account or who paid.')
  })

  it('has nobody to say that to who is alone', async () => {
    const api = new SettleApi()
    api.capabilities[shell.ids.personal]!.limits.members = { used: 1, limit: 1, period: null }
    const view = await openPage(payPage(ids.paper), api)
    await view.account('account', 'Savings')
    expect(view.has('private-payment')).toBe(false)
  })

  it('follows what somebody else paid meanwhile', async () => {
    const api = new SettleApi()
    const view = await openPage(payPage(ids.dinner), api)
    api.tie(api.due(ids.dinner), data.egp(40000), api.add(data.egp(40000), { type: 'income', direction: 'in' }))
    await view.submit('payment-form')
    expect(onScreen(view, 'left-changed')).toMatch(/paid of this amount meanwhile\. .*50\.50 is left to pay now/)
    expect(view.field('amount')).toBe('50.50')
    expect(document.activeElement).not.toBe(document.body)
    await view.submit('payment-form')
    await arrive(page(ids.dinner))
    expect(view.text('due-status')).toContain('Paid in full')
  })

  it('keeps an amount that was typed, and says that it is too much now', async () => {
    const api = new SettleApi()
    const view = await openPage(payPage(ids.dinner), api)
    await view.fill({ amount: '100' })
    api.tie(api.due(ids.dinner), data.egp(40000), api.add(data.egp(40000), { type: 'income', direction: 'in' }))
    await view.submit('payment-form')
    expect(view.field('amount')).toBe('100')
    expect(bare(view.text('payment-form'))).toMatch(/Only .*50\.50 is left to pay\./)
  })

  it('closes the form when it was cancelled or paid meanwhile', async () => {
    const api = new SettleApi()
    const view = await openPage(payPage(ids.dinner), api)
    api.contactsApi.dues = api.contactsApi.dues.map((due) => (due.id === ids.dinner ? { ...due, status: 'cancelled', can: { ...due.can, settle: false } } : due))
    await view.submit('payment-form')
    expect(view.has('payment-form')).toBe(false)
    expect(view.text('no-payment')).toContain('is cancelled')
    expect(document.activeElement).not.toBe(document.body)
  })

  it.each([
    ['due_changed', 409, 'changed this amount just now'],
    ['contact_is_archived', 409, 'contact is archived'],
    ['balance_out_of_range', 422, 'too large'],
    ['idempotency_key_reused', 422, 'sent before with other details'],
  ])('has a sentence for %s', async (code, status, words) => {
    const api = new SettleApi()
    api.on('POST', '/dues/*/settle', fail(status, code, {}, 'raw'))
    const view = await openPage(payPage(ids.dinner), api)
    await view.submit('payment-form')
    expect(view.text('form-error')).toContain(words)
    expect(view.text('form-error')).not.toContain('raw')
    if (code === 'contact_is_archived') expect(view.get('to-contact').attributes('href')).toBe(`/en/app/contacts/${ids.ahmed}`)
  })

  it('asks for a rate the API does not know', async () => {
    const api = new SettleApi()
    api.on('POST', '/dues/*/settle', fail(422, 'exchange_rate_missing', { base: 'USD', quote: 'EGP', on: '2026-12-22' }))
    const view = await openPage(payPage(ids.website), api)
    await view.submit('payment-form')
    expect(view.has('rate-needed')).toBe(true)
    await view.submit('payment-form')
    expect(sent(api, ids.website)).toHaveLength(1)
    expect(document.activeElement?.getAttribute('name')).toBe('fx_rate')
    await view.fill({ fx_rate: '50.5' })
    await view.submit('payment-form')
    expect(sent(api, ids.website)[1]?.body).toMatchObject({ fx_typed: { rate: '50.5', per: 'USD' } })
  })

  it('puts what the API says about a field beside it', async () => {
    const api = new SettleApi()
    api.on('POST', '/dues/*/settle', fail(422, 'validation_failed', { fields: { account_id: ['Not this one.'], 'amount.amount': ['Too small.'] } }))
    const view = await openPage(payPage(ids.dinner), api)
    await view.submit('payment-form')
    expect(view.wrapper.get('[data-field="account"]').text()).toContain('Not this one.')
    expect(view.text('payment-form')).toContain('Too small.')
    expect(view.has('form-error')).toBe(false)
  })

  it('asks before what was typed is left', async () => {
    const view = await openPage(payPage(ids.dinner), new SettleApi())
    await view.fill({ amount: '100' })
    await leave(page(ids.dinner))
    expect(view.dialog().text()).toContain('not saved')
  })

  it('takes the largest amount there is', async () => {
    const api = new SettleApi()
    api.contactsApi.dues = [data.due(ids.dinner, ids.ahmed, 'All of it', { amount: data.egp(999_999_999_999_999) })]
    const view = await openPage(payPage(ids.dinner), api)
    await view.fill({ amount: '9999999999999.98' })
    expect(onScreen(view, 'stays')).toMatch(/0\.01 stays owed/)
  })
})

describe('an answer that got lost', () => {
  it('is found among the payments, and nothing is sent twice', async () => {
    const api = new SettleApi()
    const view = await openPage(payPage(ids.dinner), api)
    const net = loseAnswers('POST', `/dues/${ids.dinner}/settle`)
    await view.submit('payment-form')
    net.stop()
    await arrive(page(ids.dinner))
    expect(bare(view.toasts())).toMatch(/450\.50 is recorded/)
    expect(sent(api, ids.dinner)).toHaveLength(1)
  })

  it('may be saved when the payments cannot be read either: the same again is recorded once', async () => {
    const api = new SettleApi()
    const view = await openPage(payPage(ids.dinner), api)
    const nets = [loseAnswers('POST', `/dues/${ids.dinner}/settle`), loseAnswers('GET', `/dues/${ids.dinner}`)]
    await view.submit('payment-form')
    expect(view.text('unsure')).toContain('the payment may be recorded')
    expect(view.get('look-in-list').attributes('href')).toBe(page(ids.dinner))
    expect(document.activeElement).not.toBe(document.body)
    nets.reverse().forEach((net) => net.stop())
    await view.submit('payment-form')
    await arrive(page(ids.dinner))
    const [first, second] = sent(api, ids.dinner)
    expect(keyOf(second)).toBe(keyOf(first))
    expect(view.wrapper.findAll('[data-payment-id]')).toHaveLength(1)
  })

  it('takes a new key only for something else', async () => {
    const api = new SettleApi()
    const view = await openPage(payPage(ids.dinner), api)
    const nets = [loseAnswers('POST', `/dues/${ids.dinner}/settle`), loseAnswers('GET', `/dues/${ids.dinner}`)]
    await view.fill({ amount: '10' })
    await view.submit('payment-form')
    await view.fill({ amount: '20' })
    await view.submit('payment-form')
    nets.reverse().forEach((net) => net.stop())
    const [first, second] = sent(api, ids.dinner)
    expect(keyOf(second)).not.toBe(keyOf(first))
  })

  it('names nothing in the next workspace', async () => {
    const api = new SettleApi()
    const view = await openPage(payPage(ids.dinner), api)
    const net = holdAnswers('POST', `/dues/${ids.dinner}/settle`)
    await view.submit('payment-form')
    await toShop()
    const before = view.path()
    await net.release()
    net.stop()
    expect(view.path()).toBe(before)
    expect(view.toasts()).not.toContain('is recorded')
  })
})

describe('one that is recorded already', () => {
  const open = async (api: SettleApi, id: string) => {
    const view = await openPage(payPage(id), api)
    await view.press('mode-recorded')
    return view
  }
  const choices = (view: Awaited<ReturnType<typeof openPage>>) => view.wrapper.findAll('[data-choice]').map((row) => row.attributes('data-choice'))
  const choose = (view: Awaited<ReturnType<typeof openPage>>, id: string) => view.click(view.wrapper.get(`[data-choice="${id}"]`).element)

  it('offers those of the direction, with this contact or none', async () => {
    const api = new SettleApi()
    const summary = (id: string) => ({ id, name: 'Somebody' })
    const mine = api.add(data.egp(1000), { description: 'From Ahmed', type: 'income', direction: 'in', contact: summary(ids.ahmed) })
    const other = api.add(data.egp(1000), { description: 'From Mona', type: 'income', direction: 'in', contact: summary(ids.mona) })
    const view = await open(api, ids.dinner)
    expect(choices(view)).toEqual([mine.id, txn.salary])
    expect(choices(view)).not.toContain(other.id)
    expect(view.get('mode-recorded').attributes('aria-pressed')).toBe('true')
    expect(view.asked()).toMatchObject({ 'filter[type]': 'income' })
  })

  it('offers what went out for what was owed to somebody, and nothing cancelled', async () => {
    const view = await open(new SettleApi(), ids.paper)
    expect(view.asked()).toMatchObject({ 'filter[type]': 'expense' })
    expect(choices(view)).toContain(txn.lunch)
    expect(choices(view)).not.toContain(txn.twice)
  })

  it('leaves out what pays it already, and looks on when a page has nothing that fits', async () => {
    const api = new SettleApi()
    const tied = api.add(data.egp(1000), { description: 'First part', type: 'income', direction: 'in' })
    api.tie(api.due(ids.dinner), data.egp(1000), tied)
    for (let count = 0; count < 60; count += 1) api.add(data.egp(1000 + count), { type: 'income', direction: 'in', contact: { id: ids.mona, name: 'منى عادل' } })
    const view = await open(api, ids.dinner)
    expect(choices(view)).toEqual([txn.salary])
  })

  it('takes what fits when no amount is typed, and says what that was', async () => {
    const api = new SettleApi()
    const view = await open(api, ids.dinner)
    await choose(view, txn.salary)
    expect(view.text('chosen')).toContain('December salary')
    expect(document.activeElement).toBe(view.get('choose-another').element)
    await view.submit('payment-form')
    expect(sent(api, ids.dinner)[0]?.body).toEqual({ transaction_id: txn.salary })
    await arrive(page(ids.dinner))
    expect(bare(view.toasts())).toMatch(/450\.50 is recorded\. Nothing is owed any more\./)
  })

  it('says what stays when the transaction is the smaller one', async () => {
    const api = new SettleApi()
    const small = api.add(data.egp(10000), { description: 'A part', type: 'income', direction: 'in' })
    const view = await open(api, ids.dinner)
    await choose(view, small.id)
    await view.submit('payment-form')
    await arrive(page(ids.dinner))
    expect(bare(view.toasts())).toMatch(/100 is recorded\. .*350\.50 is still owed\./)
  })

  it('searches, and keeps what was typed on the other side', async () => {
    const view = await open(new SettleApi(), ids.paper)
    await view.press('mode-now')
    await view.fill({ description: 'Ink' })
    await view.press('mode-recorded')
    await view.wrapper.get('[name="transaction_search"]').setValue('lunch')
    await pause()
    expect(choices(view)).toEqual([txn.lunch])
    await view.wrapper.get('[name="transaction_search"]').setValue('nothing like it')
    await pause()
    expect(view.text('no-choices')).toBe('Nothing matches "nothing like it".')
    await view.press('mode-now')
    expect(view.field('description')).toBe('Ink')
    expect(isShown(view.wrapper.get('[data-pane="now"]').element)).toBe(true)
    expect(isShown(view.wrapper.get('[data-pane="recorded"]').element)).toBe(false)
  })

  it('has to be chosen, and its worth be said when it is in another currency', async () => {
    const api = new SettleApi()
    const view = await open(api, ids.paper)
    await view.submit('payment-form')
    expect(view.text('transaction-choice')).toContain('Choose the transaction.')
    expect(document.activeElement?.getAttribute('name')).toBe('transaction_search')
    await choose(view, txn.hosting)
    await view.submit('payment-form')
    expect(view.text('payment-form')).toContain('Write the amount.')
    expect(sent(api, ids.paper)).toHaveLength(0)
    await view.fill({ linked_amount: '1000' })
    await view.submit('payment-form')
    expect(sent(api, ids.paper)[0]?.body).toEqual({ transaction_id: txn.hosting, amount: data.egp(100000) })
  })

  it('asks again what the next one is worth', async () => {
    const api = new SettleApi()
    const small = api.add(data.usd(500), { description: 'Domain' })
    const view = await open(api, ids.paper)
    await choose(view, txn.hosting)
    await view.fill({ linked_amount: '1000' })
    await view.press('choose-another')
    await choose(view, small.id)
    expect(view.field('linked_amount')).toBe('')
    await view.submit('payment-form')
    expect(sent(api, ids.paper)).toHaveLength(0)
    expect(view.text('payment-form')).toContain('Write the amount.')
    expect(document.activeElement?.getAttribute('name')).toBe('linked_amount')
    await view.fill({ linked_amount: '250' })
    await view.submit('payment-form')
    expect(sent(api, ids.paper)[0]?.body).toEqual({ transaction_id: small.id, amount: data.egp(25000) })
  })

  it('says what is wrong with its amount, and forgets that with the transaction', async () => {
    const api = new SettleApi()
    const view = await open(api, ids.paper)
    await choose(view, txn.lunch)
    ;(view.wrapper.get('form [name="linked_amount"]').element as HTMLInputElement).focus()
    await view.fill({ linked_amount: 'abc' })
    await view.submit('payment-form')
    expect(sent(api, ids.paper)).toHaveLength(0)
    expect(view.text('payment-form')).toContain('Write a number')
    expect(document.activeElement?.getAttribute('name')).toBe('linked_amount')
    await view.press('choose-another')
    await choose(view, txn.lunch)
    await view.submit('payment-form')
    expect(sent(api, ids.paper)[0]?.body).toEqual({ transaction_id: txn.lunch })
  })

  it('says beside the amount how much of the transaction is free', async () => {
    const api = new SettleApi()
    const shared = api.add(data.egp(30000), { description: 'For two', type: 'income', direction: 'in' })
    api.tie(api.due(ids.kitchen), data.egp(20000), shared)
    const view = await open(api, ids.dinner)
    await choose(view, shared.id)
    await view.fill({ linked_amount: '200' })
    await view.submit('payment-form')
    expect(bare(view.text('payment-form'))).toMatch(/Only .*100 of this transaction is free\./)
    expect(document.activeElement?.getAttribute('name')).toBe('linked_amount')
  })

  it.each([
    [fail(409, 'transaction_already_linked'), 'pays this amount already'],
    [fail(409, 'transaction_over_used', { remaining: data.egp(0) }), 'pays other amounts already'],
    [fail(422, 'validation_failed', { fields: { transaction_id: ['It has another contact.'] } }), 'It has another contact.'],
  ])('says beside the transaction why it cannot be this one', async (answer, words) => {
    const api = new SettleApi()
    api.on('POST', '/dues/*/settle', answer)
    const view = await open(api, ids.dinner)
    await choose(view, txn.salary)
    await view.submit('payment-form')
    expect(view.text('choice-error')).toContain(words)
    expect(view.has('form-error')).toBe(false)
    expect(document.activeElement).toBe(view.get('choose-another').element)
    // Another one starts without the refusal of the first.
    await view.press('choose-another')
    expect(view.text('transaction-choice')).not.toContain(words)
  })

  it('is not offered to who sees no transactions', async () => {
    const view = await openPage(payPage(ids.dinner), new SettleApi([...everyKey.filter((key) => key !== 'transactions.view'), ...data.dueKeys]))
    expect(view.has('payment-form')).toBe(true)
    expect(view.has('payment-mode')).toBe(false)
  })

  it('has a way on when the transactions do not load', async () => {
    const api = new SettleApi()
    api.on('GET', '/transactions', fail(500, 'server_error'))
    const view = await open(api, ids.dinner)
    expect(view.has('error-state')).toBe(true)
  })
})

describe('the payments of one', () => {
  const pay = (api: SettleApi, id: string, amount: number, changes: Parameters<typeof data.payment>[2]) => {
    const due = api.due(id)
    const own = `01jpay${String(amount).padStart(20, '0')}`
    api.contactsApi.pay(due, [...(due.payments ?? []), data.payment(own, data.egp(amount), changes)])
    return own
  }

  it('shows what is paid, waits and is left in words, and each payment', async () => {
    const api = new SettleApi()
    const waiting = pay(api, ids.kitchen, 100000, { status: 'pending' })
    const off = pay(api, ids.kitchen, 5000, { status: 'void' })
    const view = await openPage(page(ids.kitchen), api)
    expect(view.text('due-paid')).toMatch(/^Paid.*2,500/)
    expect(view.text('due-waiting')).toMatch(/^Waiting.*1,000/)
    expect(view.text('due-left')).toMatch(/^Left.*6,500/)
    expect(view.wrapper.get(`[data-payment-id="${waiting}"]`).text()).toContain('Waiting')
    expect(view.wrapper.get(`[data-payment-id="${off}"]`).text()).toContain('Cancelled')
    const first = view.wrapper.get(`[data-payment-id="${ids.firstPart}"]`)
    expect(bare(first.text())).toContain('Noted by Omar Adel')
    expect(first.find('[data-status]').exists()).toBe(false)
    expect(first.get('[data-testid="payment-transaction"]').attributes('href')).toBe(`/en/app/transactions/${ids.moved}`)
  })

  it('says in the list what waits', async () => {
    const api = new SettleApi()
    pay(api, ids.kitchen, 100000, { status: 'draft' })
    const view = await openPage('/en/app/dues', api)
    expect(bare(view.wrapper.get(`[data-due-id="${ids.kitchen}"]`).text())).toMatch(/1,000 waiting/)
  })

  it('tells nothing of one from a private account but that', async () => {
    const api = new SettleApi()
    pay(api, ids.paper, 1000, data.hidden)
    const view = await openPage(page(ids.paper), api)
    expect(view.text('payment-hidden')).toBe('Paid from a private account')
    expect(view.has('payment-transaction')).toBe(false)
    expect(view.text('due-payments')).not.toContain('Noted by')
  })

  it('does not call one private that only the role hides', async () => {
    const api = new SettleApi([...everyKey.filter((key) => key !== 'transactions.view'), ...data.dueKeys])
    pay(api, ids.paper, 1000, data.hidden)
    const view = await openPage(page(ids.paper), api)
    expect(view.text('payment-hidden')).toBe('Your role does not show transactions.')
  })

  it('is taken off after a question that says what stays', async () => {
    const api = new SettleApi()
    const view = await openPage(page(ids.kitchen), api)
    await view.press('payment-remove')
    expect(bare(view.dialog().text())).toMatch(/2,500 is owed again\. The transaction stays, in the balance too\./)
    await view.inDialog('confirm')
    expect(api.calls('DELETE', `/dues/${ids.kitchen}/payments/${ids.firstPart}`)).toHaveLength(1)
    expect(view.toasts()).toContain('The payment was taken off.')
    expect(view.has('no-payments')).toBe(true)
    expect(view.text('due-remaining')).toContain('10,000')
    expect(view.has('due-progress')).toBe(false)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('cannot be taken off by who may not', async () => {
    const api = new SettleApi()
    pay(api, ids.paper, 1000, { can: { remove: false } })
    const view = await openPage(page(ids.paper), api)
    expect(view.has('payment-remove')).toBe(false)
  })

  it('is off when the answer got lost', async () => {
    const api = new SettleApi()
    const view = await openPage(page(ids.kitchen), api)
    const net = loseAnswers('DELETE', `/dues/${ids.kitchen}/payments/${ids.firstPart}`)
    await view.press('payment-remove')
    await view.inDialog('confirm')
    net.stop()
    expect(view.has('no-payments')).toBe(true)
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
  })

  it('is off when somebody else was faster', async () => {
    const again = new SettleApi()
    const other = await openPage(page(ids.kitchen), again)
    again.contactsApi.pay(again.due(ids.kitchen), [])
    await other.press('payment-remove')
    await other.inDialog('confirm')
    expect(other.has('no-payments')).toBe(true)
  })

  it('stays, with the reason, when it could not be taken off', async () => {
    const api = new SettleApi()
    api.on('DELETE', '/dues/*/payments/*', fail(403, 'forbidden'))
    const view = await openPage(page(ids.kitchen), api)
    await view.press('payment-remove')
    await view.inDialog('confirm')
    expect(view.dialog().text()).toContain('API message for forbidden')
    expect(view.wrapper.findAll('[data-payment-id]')).toHaveLength(1)
  })

  it('keeps the newer version when the page is asked for again and gets no answer', async () => {
    const api = new SettleApi()
    const view = await openPage(page(ids.kitchen), api)
    api.on('GET', '/dues/*', fail(500, 'server_error'))
    await view.press('payment-remove')
    await view.inDialog('confirm')
    await settle()
    expect(view.has('stale')).toBe(true)
    expect(view.has('due')).toBe(true)
  })
})

describe('changing one that is waiting to be paid', () => {
  it('cannot go below what is paid or waits, and keeps who and which way', async () => {
    const api = new SettleApi()
    api.contactsApi.pay(api.due(ids.dinner), [data.payment('01jpay00000000000000000009', data.egp(20000), { status: 'pending' })])
    const view = await openPage(`${page(ids.dinner)}/edit`, api)
    expect(view.text('due-fixed')).toContain('waits to be counted')
    await view.fill({ amount: '199' })
    await view.submit('due-form')
    expect(bare(view.text('due-form'))).toMatch(/200 is paid or waiting, so it cannot be less\./)
    expect(api.calls('PATCH', `/dues/${ids.dinner}`)).toHaveLength(0)
  })
})
