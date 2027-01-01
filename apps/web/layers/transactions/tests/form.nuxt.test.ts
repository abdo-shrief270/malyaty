import { beforeEach, describe, expect, it } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { account, allKeys as accountKeys, ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import { FakeUpload, useFakeUploads } from '../../attachments/tests/support/fake-upload'
import { ids as categoryIds } from '../../categories/tests/fixtures/categories'
import { contactKeys, ids as contactIds } from '../../contacts/tests/fixtures/contacts'
import * as data from './fixtures/transactions'
import { TransactionsApi, viewer } from './support/transactions-api'
import { arrive, holdAnswers, leave, loseAnswers, onFixtureDay, openPage, toShop, type Page } from './support/view'

// Recording and changing, under /app/transactions/new and /app/transactions/<id>/edit.
isolateTests()
beforeEach(onFixtureDay)

const { ids } = data
const path = '/en/app/transactions'
const withoutFiles = () => new TransactionsApi([...data.allKeys, ...accountKeys, ...contactKeys, 'categories.view'])
const save = (view: Page) => view.submit('transaction-form')
const sent = (api: TransactionsApi, to = '/transactions') => api.calls('POST', to).at(-1)?.body
const keys = (api: TransactionsApi, to = '/transactions') => api.calls('POST', to).map((call) => call.headers['idempotency-key'])
const category = (view: Page, name: string, at = 0) => view.pick(view.wrapper.findAll('form [data-testid="category-picker"]')[at]!.element, name)

describe('recording', () => {
  it('takes an amount and one tap', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    expect(document.activeElement).toBe(view.wrapper.get('[name="amount"]').element)
    expect(view.accountName('account')).toBe('Pocket')
    await view.fill({ amount: '125.5' })
    await save(view)
    await arrive(path)
    expect(sent(api)).toEqual({
      type: 'expense',
      account_id: accountIds.cash,
      amount: data.egp(12_550),
      description: null,
      contact_id: null,
      tag_ids: [],
      lines: [{ category_id: null, note: null }],
      occurred_on: data.today,
      status: 'posted',
    })
    expect(keys(api)[0]).toMatch(/^[0-9a-f]{32}$/)
    expect(view.toasts()).toContain('Recorded.')
  })

  it('starts with the account of the last time, for this user and workspace', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new?type=income`, api)
    await view.account('account', 'Salary')
    await view.fill({ amount: '10' })
    await save(view)
    await arrive(path)
    await leave(`${path}/new`)
    await arrive(`${path}/new`)
    expect(view.accountName('account')).toBe('Salary')
    await toShop()
    await leave(`${path}/new`)
    await arrive(`${path}/new`)
    expect(view.accountName('account')).toBe('Pocket')
  })

  it('opens with what the address says', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new?type=income&account=${accountIds.dollars}&contact=${contactIds.delta}`, api)
    expect((view.wrapper.get('input[type="radio"][data-type="income"]').element as HTMLInputElement).checked).toBe(true)
    expect(view.accountName('account')).toBe('Dollars')
    expect((view.get('contact-picker').element as HTMLInputElement).value).toBe(api.contactsApi.contacts[1]!.name)
  })

  it('says what is missing, and goes there', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await save(view)
    expect(view.wrapper.text()).toContain('Write the amount.')
    expect(document.activeElement).toBe(view.wrapper.get('[name="amount"]').element)
    await view.fill({ amount: '0' })
    await save(view)
    expect(view.wrapper.text()).toContain('more than zero')
    expect(api.calls('POST', '/transactions')).toHaveLength(0)
  })

  it('takes the category off when the type changes to one it is not of', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await category(view, 'Rent')
    await view.wrapper.get('input[data-type="transfer"]').setValue(true)
    await view.wrapper.get('input[data-type="income"]').setValue(true)
    await view.fill({ amount: '5' })
    await save(view)
    expect(sent(api)).toMatchObject({ type: 'income', lines: [{ category_id: null }] })
  })

  it('keeps a day to come as planned, and says so before', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ amount: '6500', occurred_on: '2027-01-01' })
    expect(view.text('ahead')).toContain('we keep it as planned')
    expect(view.text('transaction-save')).toBe('Keep it as planned')
    // The choice further down says the same.
    expect(view.field('status')).toBe('pending')
    expect(view.wrapper.get('select[name="status"] option[value="posted"]').attributes('disabled')).toBeDefined()
    await save(view)
    expect(sent(api)).toMatchObject({ occurred_on: '2027-01-01', status: 'pending' })
    await arrive(path)
    expect(view.toasts()).toContain('It is not in the balance yet.')
  })

  it('keeps one waiting, or as a draft', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ amount: '10' })
    await view.wrapper.get('select[name="status"]').setValue('draft')
    expect(view.text('transaction-save')).toBe('Save the draft')
    await save(view)
    expect(sent(api)).toMatchObject({ status: 'draft' })
  })

  it('says when it waits for an approval', async () => {
    const api = withoutFiles()
    api.needsApproval = true
    const view = await openPage(`${path}/new`, api)
    await view.fill({ amount: '10' })
    await save(view)
    await arrive(path)
    expect(view.toasts()).toContain('It waits for approval before it counts.')
  })

  it('says before saving that nobody else sees it', async () => {
    const view = await openPage(`${path}/new`, withoutFiles())
    expect(view.has('only-you')).toBe(false)
    await view.account('account', 'Savings')
    expect(view.text('only-you')).toBe('Only you see it')
    expect(view.has('others-see')).toBe(false)
    await view.wrapper.get('input[data-type="transfer"]').setValue(true)
    await view.account('to', 'Pocket')
    expect(view.text('only-you')).toBe('Only you see the side of the private account')
    expect(view.text('others-see')).toBe('The others see the other side, with what you write here.')
  })

  it('puts what the API refuses next to its field', async () => {
    const api = withoutFiles().on('POST', '/transactions', fail(422, 'validation_failed', { fields: { 'lines.0.category_id': ['It is archived.'], vendor_id: ['Not here.'] } }))
    const view = await openPage(`${path}/new`, api)
    await view.fill({ amount: '10' })
    await save(view)
    expect(view.wrapper.text()).toContain('It is archived.')
    expect(view.text('form-error')).toBe('Not here.')
    expect(view.field('amount')).toBe('10')
  })

  it('leads to the accounts when there is none', async () => {
    const api = withoutFiles()
    api.accounts = []
    const view = await openPage(`${path}/new`, api)
    expect(view.get('no-account').get('a').attributes('href')).toBe('/en/app/accounts')
  })

  it('has no form for who may not record', async () => {
    const view = await openPage(`${path}/new`, viewer())
    expect(view.has('no-access')).toBe(true)
    expect(view.has('transaction-form')).toBe(false)
  })

  it('does without what the member may not see', async () => {
    const api = new TransactionsApi(['transactions.view', 'transactions.create', 'accounts.view'])
    const view = await openPage(`${path}/new`, api)
    expect(view.has('category-picker')).toBe(false)
    expect(view.has('contact-picker')).toBe(false)
    expect(view.has('tag-picker')).toBe(false)
    await view.fill({ amount: '10' })
    await save(view)
    await arrive(path)
    expect(api.calls('POST', '/transactions')).toHaveLength(1)
  })

  it('asks before what is typed goes away, and says so when it cannot ask', async () => {
    const view = await openPage(`${path}/new`, withoutFiles())
    await view.fill({ description: 'Lunch' })
    await leave(path)
    expect(view.get('unsaved').attributes('open')).toBeDefined()
    await view.inDialog('cancel')
    expect(view.field('description')).toBe('Lunch')
    await toShop()
    expect(view.toasts()).toContain('What you typed was not saved.')
  })

  it('leaves an untouched form without a question', async () => {
    const view = await openPage(`${path}/new`, withoutFiles())
    await leave(path)
    await arrive(path)
    expect(view.has('transaction-form')).toBe(false)
  })
})

describe('when no answer comes', () => {
  it('records the same once, with the same key', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ amount: '10' })
    const lost = loseAnswers('POST', '/transactions')
    await save(view)
    expect(view.get('unsure').attributes('data-unsure')).toBe('lost')
    expect(view.text('unsure')).toContain('it may be recorded')
    lost.stop()
    await save(view)
    await arrive(path)
    const [first, second] = keys(api)
    expect(second).toBe(first)
    expect(api.transactions).toHaveLength(data.transactions.length + 1)
  })

  it('gives a changed form a new key', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ amount: '10' })
    const lost = loseAnswers('POST', '/transactions')
    await save(view)
    lost.stop()
    await view.fill({ amount: '20' })
    await save(view)
    const [first, second] = keys(api)
    expect(second).not.toBe(first)
  })

  it('has the first key again after a changed form was refused, and still says what may be recorded', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ amount: '10' })
    const lost = loseAnswers('POST', '/transactions')
    await save(view)
    lost.stop()
    api.on('POST', '/transactions', fail(422, 'validation_failed', { fields: { description: ['Too odd.'], vendor_id: ['Not here.'] } }))
    await view.fill({ description: 'Tea' })
    await save(view)
    expect(view.wrapper.text()).toContain('Too odd.')
    // Both: what may be there already, and why this one is not.
    expect(view.text('form-error')).toBe('Not here.')
    expect(view.get('unsure').attributes('data-unsure')).toBe('lost')
    await view.fill({ description: '' })
    await save(view)
    const [first, second, third] = keys(api)
    expect(second).not.toBe(first)
    expect(third).toBe(first)
    // Now there is an answer to it, and it says no.
    expect(view.has('unsure')).toBe(false)
  })

  it('records the first one once when the form is changed back', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ amount: '10' })
    const lost = loseAnswers('POST', '/transactions')
    await save(view)
    await view.fill({ amount: '20' })
    await save(view)
    lost.stop()
    await view.fill({ amount: '10' })
    await save(view)
    await arrive(path)
    expect(keys(api)[2]).toBe(keys(api)[0])
    expect(api.transactions.filter((item) => item.amount.amount === 1_000)).toHaveLength(1)
  })

  it('asks to look first when the API failed, and records it anew only when told so', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ amount: '10' })
    api.on('POST', '/transactions', fail(500, 'server_error'))
    await save(view)
    expect(view.get('unsure').attributes('data-unsure')).toBe('stuck')
    await save(view)
    const before = keys(api)
    expect(before[1]).toBe(before[0])
    await view.press('save-as-new')
    expect(keys(api)[2]).not.toBe(before[0])
  })

  it('sends one of two taps', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ amount: '10' })
    void view.get('transaction-form').trigger('submit')
    void view.get('transaction-form').trigger('submit')
    await settle()
    expect(api.calls('POST', '/transactions')).toHaveLength(1)
  })

  it('does not lead into the next workspace when it comes late', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ amount: '10' })
    const held = holdAnswers('POST', '/transactions')
    void save(view)
    await settle()
    await toShop()
    const at = view.path()
    await held.release()
    held.stop()
    expect(view.path()).toBe(at)
    expect(view.toasts()).not.toContain('Recorded.')
    expect(Object.keys(window.localStorage).filter((key) => key.includes(shell.ids.shop) && key.startsWith('transactions:'))).toEqual([])
  })
})

describe('splitting', () => {
  it('shows what is left, and saves only when nothing is', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ amount: '100' })
    await view.press('split-start')
    expect(view.text('split-left')).toContain('Left to split')
    expect(view.text('split-left')).toContain('100')
    const amounts = () => view.wrapper.findAll('[data-testid="split-line"] [data-testid="money-input"]')
    expect(document.activeElement).toBe(amounts()[0]!.element)
    await category(view, 'Groceries', 0)
    await amounts()[0]!.setValue('60')
    await settle()
    expect(view.text('split-left')).toContain('40')
    await save(view)
    expect(view.text('split-error')).toBe('Write the amount of each part.')
    await amounts()[1]!.setValue('50')
    await settle()
    expect(view.text('split-left')).toContain('Too much by')
    await save(view)
    expect(view.text('split-error')).toContain('add up')
    await amounts()[1]!.setValue('')
    await settle()
    await view.press('split-rest')
    expect(view.text('split-left')).toBe('All of it is split')
    await category(view, 'Home', 1)
    await save(view)
    expect(sent(api)).toMatchObject({
      amount: data.egp(10_000),
      lines: [
        { category_id: categoryIds.groceries, amount: data.egp(6_000) },
        { category_id: categoryIds.home, amount: data.egp(4_000) },
      ],
    })
  })

  it('goes back to one category, with the focus still in the form', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ amount: '100' })
    await view.press('split-start')
    await view.click(view.wrapper.findAll('[data-testid="split-remove"]')[1]!.element)
    expect(view.has('split-line')).toBe(false)
    expect(view.get('split').element.contains(document.activeElement)).toBe(true)
    await save(view)
    expect(sent(api)).toMatchObject({ lines: [{ category_id: null, note: null }] })
  })
})

describe('a transfer', () => {
  it('goes from one account to another, which cannot be the same', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new?type=transfer`, api)
    await view.fill({ amount: '250' })
    await save(view)
    expect(view.wrapper.text()).toContain('Choose the account it goes to.')
    await view.account('to', 'Phone')
    expect(view.wrapper.find('[name="received"]').exists()).toBe(false)
    await save(view)
    expect(sent(api, '/transactions/transfer')).toEqual({ from_account_id: accountIds.cash, to_account_id: accountIds.wallet, amount: data.egp(25_000), description: null, contact_id: null, tag_ids: [], occurred_on: data.today, status: 'posted' })
  })

  it('asks for both amounts between two currencies, and says what one unit cost', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new?type=transfer&account=${accountIds.dollars}`, api)
    await view.account('to', 'Pocket')
    // The two amounts are the rate.
    expect(view.has('entry-rate')).toBe(false)
    await view.fill({ amount: '100' })
    await save(view)
    expect(document.activeElement).toBe(view.wrapper.get('[name="received"]').element)
    await view.fill({ received: '5423' })
    expect(view.text('unit-cost')).toContain('54.23')
    await save(view)
    expect(sent(api, '/transactions/transfer')).toMatchObject({ amount: data.usd(10_000), received: data.egp(542_300) })
    expect(sent(api, '/transactions/transfer')).not.toHaveProperty('fx_typed')
  })
})

describe('another currency', () => {
  const kuwaiti = account({ id: accountIds.unknown, type: 'bank', name: 'Kuwait', currency: 'KWD', sort: 9 })
  const withKuwait = () => {
    const api = withoutFiles()
    api.accounts = [...api.accounts, kuwaiti]
    return api
  }

  it('does not read what arrives in the currency of the next account', async () => {
    const api = withKuwait()
    const view = await openPage(`${path}/new?type=transfer&account=${accountIds.dollars}`, api)
    await view.account('to', 'Pocket')
    await view.fill({ amount: '100', received: '5423' })
    // While the field is away.
    await view.wrapper.get('input[data-type="expense"]').setValue(true)
    await view.wrapper.get('input[data-type="transfer"]').setValue(true)
    expect(view.field('received')).toBe('5,423')
    await view.account('to', 'Kuwait')
    expect(view.field('received')).toBe('')
    expect(view.text('asks-again')).toBe('The currency changed, so write the amount again.')
    await save(view)
    expect(api.calls('POST', '/transactions/transfer')).toHaveLength(0)
    await view.fill({ received: '30' })
    expect(view.has('asks-again')).toBe(false)
    await save(view)
    expect(sent(api, '/transactions/transfer')).toMatchObject({ amount: data.usd(10_000), received: { amount: 30_000, currency: 'KWD' } })
  })

  it('does not take the amounts of the parts along, also when they are out of sight', async () => {
    const api = withKuwait()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ amount: '100' })
    await view.press('split-start')
    const amounts = () => view.wrapper.findAll('[data-testid="split-line"] [data-testid="money-input"]')
    await amounts()[0]!.setValue('60')
    await amounts()[1]!.setValue('40')
    await view.account('account', 'Phone')
    expect((amounts()[0]!.element as HTMLInputElement).value).toBe('60')
    await view.wrapper.get('input[data-type="transfer"]').setValue(true)
    await view.account('from', 'Kuwait')
    await view.wrapper.get('input[data-type="expense"]').setValue(true)
    expect(amounts().map((input) => (input.element as HTMLInputElement).value)).toEqual(['', ''])
    expect(view.has('asks-again')).toBe(true)
    // The whole one is in sight beside its currency, and stays.
    expect(view.field('amount')).toBe('100')
  })
})

describe('a foreign currency', () => {
  const inDollars = async (api: TransactionsApi) => {
    const view = await openPage(`${path}/new?account=${accountIds.dollars}`, api)
    await view.fill({ amount: '20' })
    return view
  }

  it('shows the rate of the day, and sends none when nobody typed one', async () => {
    const api = withoutFiles()
    const view = await inDollars(api)
    expect(view.text('entry-rate')).toMatch(/Rate of the day: 1 USD = [\d.]+ EGP/)
    await save(view)
    expect(sent(api)).not.toHaveProperty('fx_typed')
  })

  it('sends a typed one as typed', async () => {
    const api = withoutFiles()
    const view = await inDollars(api)
    await view.press('rate-type')
    expect(document.activeElement).toBe(view.get('rate-input').element)
    await view.get('rate-input').setValue('٥٠٫٥')
    await save(view)
    expect(sent(api)).toMatchObject({ fx_typed: { rate: '50.5', per: 'USD' } })
  })

  it('takes one the other way round, and shows both', async () => {
    const api = withoutFiles()
    const view = await inDollars(api)
    await view.press('rate-type')
    await view.press('rate-turn')
    await view.get('rate-input').setValue('0.02')
    expect(view.text('rate-turned')).toContain('1 USD = 50')
    await save(view)
    expect(sent(api)).toMatchObject({ fx_typed: { rate: '0.02', per: 'EGP' } })
  })

  it('does not save what is no rate, and can go back to the one of the day', async () => {
    const api = withoutFiles()
    const view = await inDollars(api)
    await view.press('rate-type')
    await view.get('rate-input').setValue('abc')
    await save(view)
    expect(api.calls('POST', '/transactions')).toHaveLength(0)
    await view.press('rate-of-day')
    expect(document.activeElement).toBe(view.get('rate-type').element)
    await save(view)
    expect(sent(api)).not.toHaveProperty('fx_typed')
  })

  it('has to be told the rate when the API knows none', async () => {
    const api = withoutFiles()
    const view = await inDollars(api)
    api.on('POST', '/transactions', fail(422, 'exchange_rate_missing', { base: 'USD', quote: 'EGP', on: data.today }))
    await save(view)
    expect(view.has('rate-needed')).toBe(true)
    await save(view)
    expect(api.calls('POST', '/transactions')).toHaveLength(1)
    await view.get('rate-input').setValue('50')
    await save(view)
    expect(sent(api)).toMatchObject({ fx_typed: { rate: '50', per: 'USD' } })
  })

  it('says nothing about a rate it may not look up, and still takes one', async () => {
    const api = withoutFiles()
    api.isOff = true
    const view = await inDollars(api)
    expect(view.text('rate-later')).toContain('We use the exchange rate of the day.')
  })
})

describe('files of a new one', () => {
  const file = () => new File(['x'], 'receipt.pdf', { type: 'application/pdf' })
  const attach = async (view: Page) => {
    const input = view.wrapper.get('[data-testid="more"] input[type="file"]')
    Object.defineProperty(input.element, 'files', { value: [file()], configurable: true })
    await input.trigger('change')
    await settle()
  }

  it('are sent after it is saved', async () => {
    const api = new TransactionsApi()
    const view = await openPage(`${path}/new`, api)
    useFakeUploads(api)
    await attach(view)
    await view.fill({ amount: '10' })
    await save(view)
    await arrive(path)
    expect(api.calls('POST', '/attachments').at(-1)!.body).toMatchObject({ attachable_type: 'transaction', attachable_id: api.transactions.find((item) => item.amount.amount === 1_000)!.id })
  })

  it('stay with their transaction when they do not arrive, which is not saved again', async () => {
    const api = new TransactionsApi()
    const view = await openPage(`${path}/new`, api)
    useFakeUploads(api, { hold: true })
    await attach(view)
    await view.fill({ amount: '10' })
    await save(view)
    FakeUpload.all.at(-1)!.lose()
    await settle()
    expect(view.text('transaction-files')).toContain('Only its files are left.')
    expect(view.has('transaction-form')).toBe(false)
    await leave(path)
    expect(view.dialog().text()).toContain('some of its files have not arrived')
    await view.inDialog('confirm')
    await arrive(path)
    expect(api.calls('POST', '/transactions')).toHaveLength(1)
  })
})

describe('changing one', () => {
  it('starts with what there is, and sends only what is different', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/${ids.lunch}/edit`, api)
    expect(view.field('amount')).toBe('125.50')
    expect(view.field('description')).toBe('Lunch with Omar')
    expect(view.wrapper.find('select[name="status"]').exists()).toBe(false)
    await view.fill({ description: 'Dinner' })
    await save(view)
    await arrive(`${path}/${ids.lunch}`)
    expect(api.calls('PATCH', `/transactions/${ids.lunch}`).map((call) => call.body)).toEqual([{ description: 'Dinner' }])
    expect(view.toasts()).toContain('Saved.')
  })

  it('sends the parts with a new amount', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/${ids.market}/edit`, api)
    await view.fill({ amount: '900' })
    expect(view.text('split-left')).toContain('100')
    await view.wrapper.findAll('[data-testid="split-line"] [data-testid="money-input"]')[1]!.setValue('300')
    await settle()
    await save(view)
    const [body] = api.calls('PATCH', `/transactions/${ids.market}`).map((call) => call.body)
    expect(body).toEqual({
      amount: data.egp(90_000),
      lines: [
        { id: data.transactions[5]!.lines[0]!.id, category_id: categoryIds.groceries, note: null, amount: data.egp(60_000) },
        { id: data.transactions[5]!.lines[1]!.id, category_id: categoryIds.home, note: 'Two lamps', amount: data.egp(30_000) },
      ],
    })
  })

  it('does not take a day to come for one that is recorded', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/${ids.lunch}/edit`, api)
    await view.fill({ occurred_on: '2027-02-01' })
    await save(view)
    expect(view.wrapper.text()).toContain('its day cannot be one that has not come yet')
    expect(api.requests.some((call) => call.method === 'PATCH')).toBe(false)
  })

  it('shows the rate it was recorded with until its day changes, and takes a typed one back', async () => {
    const api = withoutFiles()
    api.transactions = data.transactions.map((item) => (item.id === ids.hosting ? { ...item, fx_typed: { rate: '49', per: 'USD' } } : item))
    const view = await openPage(`${path}/${ids.hosting}/edit`, api)
    expect((view.get('rate-input').element as HTMLInputElement).value).toBe('49')
    await view.press('rate-of-day')
    await save(view)
    expect(api.calls('PATCH', `/transactions/${ids.hosting}`)[0]!.body).toEqual({ fx_typed: null })
  })

  it('shows the rate of what left the first account, also from the side where it arrived', async () => {
    const kuwaiti = account({ id: accountIds.unknown, type: 'bank', name: 'Kuwait', currency: 'KWD', sort: 9 })
    const own = { id: kuwaiti.id, name: kuwaiti.name, type: kuwaiti.type }
    const [out, into] = [data.usd(10_000), { amount: 30_710, currency: 'KWD' }]
    const both = { type: 'transfer' as const, base_amount: data.egp(542_300) }
    const api = withoutFiles()
    api.accounts = [...api.accounts, kuwaiti]
    api.transactions = [
      data.transaction(ids.toSavings, out, { ...both, account: data.accountOf(accountIds.dollars), fx_rate: '54.23000000', counterpart: { is_hidden: false, transaction_id: ids.inSavings, account: own, amount: into } }),
      data.transaction(ids.inSavings, into, { ...both, direction: 'in', account: own, fx_rate: '176.58742999', counterpart: { is_hidden: false, transaction_id: ids.toSavings, account: data.accountOf(accountIds.dollars), amount: out } }),
    ]
    const view = await openPage(`${path}/${ids.inSavings}/edit`, api)
    expect(view.text('entry-rate')).toContain('1 USD = 54.23 EGP')
    // One that was typed is of the outgoing side as well.
    api.transactions = api.transactions.map((item) => (item.id === ids.toSavings ? { ...item, fx_typed: { rate: '54', per: 'USD' } } : item))
    await leave(path)
    await arrive(path)
    await leave(`${path}/${ids.inSavings}/edit`)
    await arrive(`${path}/${ids.inSavings}/edit`)
    expect((view.get('rate-input').element as HTMLInputElement).value).toBe('54')
    await view.press('rate-of-day')
    await save(view)
    expect(api.calls('PATCH', `/transactions/${ids.inSavings}`)[0]!.body).toEqual({ fx_typed: null })
  })

  it('takes a change that was saved after all for saved', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/${ids.lunch}/edit`, api)
    const lost = loseAnswers('PATCH', `/transactions/${ids.lunch}`)
    await view.fill({ description: 'Dinner' })
    await save(view)
    lost.stop()
    await arrive(`${path}/${ids.lunch}`)
    expect(api.calls('PATCH', `/transactions/${ids.lunch}`)).toHaveLength(1)
  })

  it('keeps what is typed when it was refused, beside what somebody else changed', async () => {
    const api = withoutFiles().on('PATCH', `/transactions/${ids.lunch}`, () => {
      api.transactions = api.transactions.map((item) => (item.id === ids.lunch ? { ...item, occurred_on: '2026-12-19' } : item))
      return fail(409, 'transaction_needs_approval')
    })
    const view = await openPage(`${path}/${ids.lunch}/edit`, api)
    await view.fill({ description: 'Dinner' })
    await save(view)
    expect(view.text('form-error')).toContain('needs an approval')
    expect(view.field('description')).toBe('Dinner')
    expect(view.field('occurred_on')).toBe('2026-12-19')
  })

  it('is not there for what may not be changed', async () => {
    const api = withoutFiles()
    api.transactions = [{ ...data.transactions[1]!, can: data.nothing, in_use_by: { module: 'credit_cards', message: 'An installment plan needs it.' } }]
    const view = await openPage(`${path}/${ids.lunch}/edit`, api)
    expect(view.text('no-change')).toBe('An installment plan needs it.')
  })

  it('says when it is gone', async () => {
    const api = withoutFiles()
    api.transactions = []
    const view = await openPage(`${path}/${ids.salary}/edit`, api)
    expect(view.has('gone')).toBe(true)
  })
})
