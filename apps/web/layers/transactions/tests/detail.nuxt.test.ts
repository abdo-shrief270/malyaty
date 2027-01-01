import { beforeEach, describe, expect, it } from 'vitest'
import type { Transaction } from '#layers/transactions/app/types/transactions'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import { ids as contactIds } from '../../contacts/tests/fixtures/contacts'
import * as data from './fixtures/transactions'
import { everyKey, TransactionsApi, viewer } from './support/transactions-api'
import { arrive, holdAnswers, loseAnswers, onFixtureDay, openPage, toShop } from './support/view'

// One transaction, under /app/transactions/<id>.
isolateTests()
beforeEach(onFixtureDay)

const { ids } = data
const path = '/en/app/transactions'
const of = (id: string) => `${path}/${id}`
const only = (...transactions: (typeof data.transactions)[number][]) => {
  const api = new TransactionsApi()
  api.transactions = transactions
  return api
}
const onlyFor = (keys: string[], transaction: Transaction) => {
  const api = new TransactionsApi([...everyKey, ...keys])
  api.transactions = [transaction]
  return api
}
const find = (id: string) => data.transactions.find((item) => item.id === id)!

describe('what it shows', () => {
  it('has everything there is to know', async () => {
    const view = await openPage(of(ids.lunch), new TransactionsApi())
    expect(view.text('page-title')).toBe('Lunch with Omar')
    expect(view.text('amount')).toContain('125.50')
    expect(view.text('category')).toContain('Eating out')
    expect(view.text('tags')).toContain('work')
    expect(view.text('day')).toBe('22 Dec 2026')
    // The normal case needs no word.
    expect(view.wrapper.find('[data-status]').exists()).toBe(false)
    expect(view.has('only-you')).toBe(false)
    expect(view.has('source')).toBe(false)
  })

  it('marks what comes in with a plus as long as it is not cancelled', async () => {
    const salary = { ...find(ids.salary), status: 'pending' as const }
    const view = await openPage(of(ids.salary), only(salary))
    expect(view.text('amount')).toContain('+18,450.50')
    expect(view.get('amount').get('[data-testid="money"]').classes()).toContain('text-muted!')
    await view.press('do-void')
    await view.dialog().get('textarea').setValue('Twice')
    await view.inDialog('confirm')
    expect(view.text('amount')).not.toContain('+')
  })

  it('has the parts with their notes', async () => {
    const view = await openPage(of(ids.market), new TransactionsApi())
    expect(view.text('parts')).toMatch(/Split into 2.*Groceries.*600.*Home.*Two lamps.*200/)
  })

  it('has both sides of a transfer, and who alone sees this one', async () => {
    const view = await openPage(of(ids.inSavings), new TransactionsApi())
    expect(view.text('side-from')).toBe('FromSalary')
    expect(view.text('side-to')).toBe('ToSavings')
    expect(view.get('side-to').get('a').attributes('href')).toBe(`/en/app/accounts/${accountIds.savings}`)
    expect(view.text('only-you')).toBe('Only you see it')
    expect(view.has('category')).toBe(false)
  })

  it('says when the other side is private to somebody, and nothing in place of what is not known', async () => {
    const view = await openPage(of(ids.hidden), only(data.hidden))
    expect(view.text('side-to')).toContain("Another member's private account")
    expect(view.has('worth')).toBe(false)
    expect(view.has('do-edit')).toBe(false)
  })

  it('says what a foreign amount is worth, and at which rate', async () => {
    const view = await openPage(of(ids.hosting), new TransactionsApi())
    expect(view.text('worth')).toMatch(/1,000.*1 USD = 50 EGP/)
  })

  it('shows a typed rate as it was typed', async () => {
    const view = await openPage(of(ids.hosting), only({ ...find(ids.hosting), fx_typed: { rate: '0.0205', per: 'EGP' } }))
    expect(view.text('worth')).toContain('1 EGP = 0.0205 USD')
  })

  const held = { in_use_by: { module: 'dues', message: 'It pays an amount owed. Cancel it first.' } }
  it('says what holds it', async () => {
    const view = await openPage(of(ids.lunch), only({ ...find(ids.lunch), ...held }))
    expect(view.text('in-use')).toBe('It pays an amount owed. Cancel it first.')
  })

  it('says nothing of it once it is cancelled', async () => {
    const view = await openPage(of(ids.twice), only({ ...find(ids.twice), ...held }))
    expect(view.text('void-reason')).toContain('Recorded twice')
    expect(view.has('in-use')).toBe(false)
  })

  it('says why it was cancelled, and where it came from', async () => {
    const view = await openPage(of(ids.twice), only({ ...find(ids.twice), source: 'template' }))
    expect(view.text('void-reason')).toContain('Recorded twice')
    expect(view.text('source')).toBe('From a template')
    expect(view.has('do-void')).toBe(false)
    expect(view.has('do-post')).toBe(false)
  })

  it('leads from the money of a loan or a shared expense to that', async () => {
    const lent: Transaction = { ...find(ids.lunch), contact: { id: contactIds.ahmed, name: 'Ahmed' }, in_use_by: { module: 'people_ledger', message: 'It belongs to a loan.' } }
    const api = onlyFor(['people_ledger.view', 'dues.view'], lent)
    const loan = (own: string, transaction: string | null) => ({ id: own, transaction: transaction && { transaction_id: transaction } })
    api.on('GET', '/loans', ({ query }) => (query.get('cursor') ? ok({ data: [loan('01jloan2', ids.lunch)], meta: { next_cursor: null } }) : ok({ data: [loan('01jloan1', null)], meta: { next_cursor: 'more' } })))
    const view = await openPage(of(ids.lunch), api)
    expect(view.text('in-use')).toContain('It belongs to a loan.')
    expect(api.calls('GET', '/loans')).toHaveLength(0)
    await view.press('open-holder')
    await arrive('/en/app/people/loans/01jloan2')
    expect(Object.fromEntries(api.calls('GET', '/loans')[0]!.query)).toMatchObject({ 'filter[contact_id]': contactIds.ahmed })
  })

  it('says so when what holds it is not found', async () => {
    const api = onlyFor(['shared_expenses.view', 'dues.view'], { ...find(ids.lunch), in_use_by: { module: 'shared_expenses', message: 'It is split.' } })
    api.on('GET', '/shared-expenses', ok({ data: [], meta: { next_cursor: null } }))
    const view = await openPage(of(ids.lunch), api)
    await view.press('open-holder')
    expect(view.text('holder-error')).toContain('It was not found')
    expect(Object.fromEntries(api.calls('GET', '/shared-expenses')[0]!.query)).toMatchObject({ 'filter[transaction_id]': ids.lunch })
  })

  it.each<[string, boolean, Transaction, string[]]>([
    ['a cost', true, find(ids.lunch), ['shared_expenses.create', 'dues.create']],
    ['a cost, where splitting does not exist,', false, find(ids.lunch), []],
    ['money that came in', false, find(ids.salary), ['shared_expenses.create', 'dues.create']],
    ['what waits', false, find(ids.waiting), ['shared_expenses.create', 'dues.create']],
    ['what is split already', false, { ...find(ids.lunch), in_use_by: { module: 'shared_expenses', message: 'It is split.' } }, ['shared_expenses.create', 'dues.create']],
  ])('offers to split what can be split: %s %s', async (_name, isOffered, transaction, keys) => {
    const view = await openPage(of(transaction.id), onlyFor(keys, transaction))
    expect(view.has('do-split')).toBe(isOffered)
    if (isOffered) expect(view.get('do-split').attributes('href')).toBe(`/en/app/shared-expenses/new?transaction=${transaction.id}`)
  })

  it('has no actions for a viewer', async () => {
    const view = await openPage(of(ids.waiting), viewer())
    for (const action of ['post', 'submit', 'edit', 'void', 'delete', 'template']) expect(view.has(`do-${action}`)).toBe(false)
  })

  it('says when it is gone', async () => {
    const api = only()
    const view = await openPage(of(ids.lunch), api)
    expect(view.text('gone')).toContain('This transaction is not here.')
  })

  it('tries again after a failure, with the focus on the page', async () => {
    const api = new TransactionsApi().on('GET', '/transactions/*', fail(500, 'server_error'))
    const view = await openPage(of(ids.lunch), api)
    api.on('GET', '/transactions/*', { status: 200, body: { data: find(ids.lunch) } })
    await view.retry()
    expect(view.text('page-title')).toBe('Lunch with Omar')
    expect(document.activeElement).not.toBe(document.body)
  })

  it('shows a member without the right nothing', async () => {
    const api = new TransactionsApi(['accounts.view'])
    const view = await openPage(of(ids.lunch), api)
    expect(view.has('no-access')).toBe(true)
    expect(api.calls('GET', `/transactions/${ids.lunch}`)).toHaveLength(0)
  })
})

describe('what can be done', () => {
  it('records one that waited, and asks for the balances again', async () => {
    const api = new TransactionsApi()
    const view = await openPage(of(ids.waiting), api)
    expect(view.text('do-post')).toBe('Record it now')
    const before = api.calls('GET', '/accounts').length
    await view.press('do-post')
    expect(view.toasts()).toContain('Recorded.')
    expect(view.has('do-post')).toBe(false)
    expect(view.wrapper.find('[data-status]').exists()).toBe(false)
    expect(api.calls('GET', '/accounts').length).toBeGreaterThan(before)
    expect(api.calls('POST', `/transactions/${ids.waiting}/post`)[0]!.headers['idempotency-key']).toBeTruthy()
    expect(document.activeElement).not.toBe(document.body)
  })

  it('says that it waits for an approval, which is no failure', async () => {
    const api = new TransactionsApi()
    api.needsApproval = true
    const view = await openPage(of(ids.waiting), api)
    await view.press('do-post')
    expect(view.toasts()).toContain('It waits for approval before it counts.')
    expect(view.has('action-error')).toBe(false)
  })

  it('keeps a draft waiting, and deletes one', async () => {
    const api = new TransactionsApi()
    const view = await openPage(of(ids.gift), api)
    expect(view.has('do-void')).toBe(false)
    await view.press('do-submit')
    expect(view.wrapper.get('[data-status]').text()).toBe('Waiting')
    expect(view.has('do-delete')).toBe(false)
  })

  it('goes back to the list after deleting a draft', async () => {
    const api = new TransactionsApi()
    const view = await openPage(of(ids.gift), api)
    await view.press('do-delete')
    await view.inDialog('confirm')
    await arrive(path)
    expect(view.rows()).not.toContain(ids.gift)
    expect(view.toasts()).toContain('The draft was deleted.')
  })

  it('cancels with a reason', async () => {
    const api = new TransactionsApi()
    const view = await openPage(of(ids.toSavings), api)
    await view.press('do-void')
    expect(view.dialog().text()).toContain('the balance of both accounts')
    await view.inDialog('confirm')
    expect(view.dialog().text()).toContain('Write why it is cancelled.')
    await view.dialog().get('textarea').setValue(' Wrong day ')
    await view.inDialog('confirm')
    expect(api.calls('POST', `/transactions/${ids.toSavings}/void`)[0]!.body).toEqual({ reason: 'Wrong day' })
    expect(view.text('void-reason')).toContain('Wrong day')
    expect(document.activeElement).not.toBe(document.body)
  })

  it('takes one that was cancelled after all for cancelled', async () => {
    const api = new TransactionsApi()
    const view = await openPage(of(ids.lunch), api)
    await view.press('do-void')
    await view.dialog().get('textarea').setValue('Twice')
    const lost = loseAnswers('POST', `/transactions/${ids.lunch}/void`)
    await view.inDialog('confirm')
    lost.stop()
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(view.wrapper.get('[data-status]').text()).toBe('Cancelled')
  })

  it('shows the newest after a refusal, with the reason', async () => {
    const api = new TransactionsApi().on('POST', `/transactions/${ids.waiting}/post`, () => {
      api.transactions = api.transactions.map((item) => (item.id === ids.waiting ? { ...item, status: 'posted', can: data.canOf('posted') } : item))
      return fail(409, 'transaction_wrong_status', { status: 'posted' })
    })
    const view = await openPage(of(ids.waiting), api)
    await view.press('do-post')
    expect(view.text('action-error')).toContain('changed this transaction meanwhile')
    expect(view.has('do-post')).toBe(false)
  })

  it('says why one of a day to come is not recorded', async () => {
    const api = new TransactionsApi().on('POST', `/transactions/${ids.rent}/post`, fail(422, 'validation_failed', { fields: { occurred_on: ['This day has not come yet.'] } }))
    const view = await openPage(of(ids.rent), api)
    await view.press('do-post')
    expect(view.text('action-error')).toBe('This day has not come yet.')
  })

  it('says nothing in the next workspace when the answer comes late', async () => {
    const view = await openPage(of(ids.waiting), new TransactionsApi())
    const held = holdAnswers('POST', `/transactions/${ids.waiting}/post`)
    void view.press('do-post')
    await settle()
    await toShop()
    await held.release()
    held.stop()
    expect(view.toasts()).not.toContain('Recorded.')
  })

  it('makes a template of it', async () => {
    const view = await openPage(of(ids.lunch), new TransactionsApi())
    expect(view.get('do-template').attributes('href')).toBe(`${path}/templates/new?from=${ids.lunch}`)
  })
})
