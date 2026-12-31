import { beforeEach, describe, expect, it } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { ids as categoryIds } from '../../categories/tests/fixtures/categories'
import { everyKey, TransactionsApi } from '../../transactions/tests/support/transactions-api'
import { arrive, holdAnswers, leave, loseAnswers, onFixtureDay, openPage, toShop, type Page } from '../../transactions/tests/support/view'
import * as data from './fixtures/accounts'

// Comparing the balance of an account with the real one, under /app/accounts/<id>/check, and the earlier checks.
isolateTests()
beforeEach(onFixtureDay)

const { ids, egp } = data
const account = (id: string) => `/en/app/accounts/${id}`
const check = (id: string) => `${account(id)}/check`
const route = (id: string) => `/accounts/${id}/reconcile`
const sent = (api: TransactionsApi, id: string) => api.calls('POST', route(id)).map((call) => call.body)
const keys = (api: TransactionsApi, id: string) => api.calls('POST', route(id)).map((call) => call.headers['idempotency-key'])
const plain = (text: string) => text.replace(/[\u2066-\u2069]/g, '')
const difference = (view: Page) => plain(view.get('difference').findAll('p').map((line) => line.text()).join(' '))
const save = (view: Page) => view.submit('check-form')
const type = (view: Page, amount: string) => view.fill({ statement_balance: amount })
const rows = (view: Page) => view.wrapper.findAll('[data-check-id]').map((row) => plain(row.text().replace(/\s+/g, ' ')))
const focused = () => (document.activeElement as HTMLInputElement | null)?.name || document.activeElement?.getAttribute('data-testid')

describe('checking the balance', () => {
  it('is offered where the API says it can be done', async () => {
    const api = new TransactionsApi()
    const view = await openPage(account(ids.cash), api)
    expect(view.get('account-check').attributes('href')).toBe(check(ids.cash))
    view.wrapper.unmount()

    api.accounts = data.accounts.map((item) => ({ ...item, can: { ...item.can, reconcile: false } }))
    const other = await openPage(account(ids.cash), api)
    expect(other.has('account-check')).toBe(false)
    expect(other.has('account-checks')).toBe(true)
    await leave(check(ids.cash))
    await arrive(check(ids.cash))
    expect(other.text('no-check')).toBe('You may not check the balance of this account.')
    expect(api.calls('GET', `/accounts/${ids.cash}/balance`)).toHaveLength(0)
  })

  it('says why there is none for an account in the archive, or one that is not there', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.oldBank), api)
    expect(view.text('no-check')).toContain('Restore it before')
    view.wrapper.unmount()
    const gone = await openPage(check(ids.unknown), api)
    expect(gone.has('account-missing')).toBe(true)
  })

  it('is closed to who may not see accounts', async () => {
    const api = new TransactionsApi(['transactions.view', 'transactions.create'])
    const view = await openPage(check(ids.cash), api)
    expect(view.has('check-form')).toBe(false)
    expect(api.requests.some((call) => call.path.startsWith('/accounts'))).toBe(false)
  })

  it('shows what the app has, and says the difference before it is recorded', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.cash), api)
    expect(view.text('app-balance')).toContain('850')
    expect(view.field('statement_on')).toBe('2026-12-22')
    expect(focused()).toBe('statement_balance')
    expect(difference(view)).toBe('')
    await type(view, '970')
    expect(difference(view)).toBe('Difference EGP 120 more than the app has. It is recorded as received.')
    await save(view)
    await arrive(account(ids.cash))
    expect(sent(api, ids.cash)).toEqual([{ statement_balance: egp(97_000), app_balance: egp(85_000), statement_on: '2026-12-22' }])
    expect(keys(api, ids.cash)[0]).toMatch(/^[0-9a-f]{32}$/)
    expect(view.toasts()).toContain('The correction is recorded.')
    expect(view.text('account-figure')).toContain('970')
    expect(rows(view)[0]).toMatch(/^22 Dec 2026 ?EGP 120 more than the app had/)
  })

  it('keeps only the day when it matches', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.cash), api)
    await type(view, '850')
    expect(difference(view)).toBe('It matches Nothing is corrected. We only keep the day you checked it.')
    await view.press('more-fields')
    expect(view.has('no-category')).toBe(true)
    await save(view)
    await arrive(account(ids.cash))
    expect(sent(api, ids.cash)[0]).toEqual({ statement_balance: egp(85_000), app_balance: egp(85_000), statement_on: '2026-12-22' })
    expect(view.toasts()).toContain('It matches. We kept the day.')
    expect(rows(view)[0]).toContain('It matched')
  })

  it('takes a category of the kind that fits and a note, and keeps the choice while the amount is typed again', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.cash), api)
    await type(view, '800')
    expect(difference(view)).toContain('EGP 50 less than the app has. It is recorded as spent.')
    await view.press('more-fields')
    await view.pick(view.get('category-picker').element, 'Groceries')
    await view.fill({ note: 'The drawer' })
    await type(view, '8000')
    expect((view.get('category-picker').element as HTMLInputElement).value).toBe('')
    await type(view, '800')
    expect((view.get('category-picker').element as HTMLInputElement).value).toBe('Groceries (Food)')
    await save(view)
    expect(sent(api, ids.cash)[0]).toMatchObject({ note: 'The drawer', category_id: categoryIds.groceries })
  })

  it('asks what is owed on a card as a positive number, and sends it below zero', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.card), api)
    expect(view.text('app-balance')).toMatch(/You owe ?EGP ?3,750\.25/)
    expect(view.wrapper.text()).toContain('How much do you owe?')
    await type(view, '4000.25')
    expect(difference(view)).toContain('You owe EGP 250 more than the app has. It is recorded as spent.')
    await view.wrapper.get('input[name="bank_owes"]').setValue(true)
    expect(view.wrapper.text()).toContain('How much does the bank owe you?')
    await type(view, '100')
    expect(difference(view)).toContain('You owe EGP 3,850.25 less than the app has. It is recorded as received.')
    await view.wrapper.get('input[name="bank_owes"]').setValue(false)
    await type(view, '4000.25')
    await save(view)
    await arrive(account(ids.card))
    expect(sent(api, ids.card)[0]).toMatchObject({ statement_balance: egp(-400_025), app_balance: egp(-375_025) })
    expect(rows(view)[0]).toContain('You owed EGP 250 more than the app had')
  })

  it('says it from the side of the bank when it owes in both', async () => {
    const api = new TransactionsApi()
    api.accounts = api.accounts.map((item) => (item.id === ids.card ? { ...item, current_balance: egp(5_000) } : item))
    const view = await openPage(check(ids.card), api)
    await view.wrapper.get('input[name="bank_owes"]').setValue(true)
    await type(view, '80')
    expect(difference(view)).toContain('The bank owes you EGP 30 more than the app has.')
    await save(view)
    expect(sent(api, ids.card)[0]).toMatchObject({ statement_balance: egp(8_000) })
  })

  it('takes a balance below zero, and none that is too far away', async () => {
    const api = new TransactionsApi()
    api.accounts = api.accounts.map((item) => (item.id === ids.bank ? { ...item, current_balance: egp(-9_007_199_254_740_991) } : item))
    const view = await openPage(check(ids.bank), api)
    await type(view, '90071992547409.91')
    expect(view.wrapper.text()).toContain('The difference is too large to record.')
    expect(view.text('difference')).toBe('')
    await save(view)
    expect(sent(api, ids.bank)).toEqual([])
    expect(focused()).toBe('statement_balance')
    await type(view, '-90071992547400.91')
    expect(difference(view)).toContain('EGP 9 more')
    await save(view)
    expect(sent(api, ids.bank)[0]).toMatchObject({ statement_balance: egp(-9_007_199_254_740_091) })
  })

  it('says what is missing, and goes there', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.cash), api)
    await save(view)
    expect(view.wrapper.text()).toContain('Write the amount, or 0.')
    expect(focused()).toBe('statement_balance')
    await type(view, '0')
    await save(view)
    expect(sent(api, ids.cash)[0]).toMatchObject({ statement_balance: egp(0) })
  })
})

describe('another day', () => {
  it('is compared with what the app had then', async () => {
    const api = new TransactionsApi()
    api.balances = { '2026-12-10': 60_000 }
    const view = await openPage(check(ids.cash), api)
    await type(view, '700')
    await view.fill({ statement_on: '2026-12-10' })
    expect(view.text('app-balance')).toContain('600')
    expect(difference(view)).toContain('EGP 100 more')
    await save(view)
    expect(sent(api, ids.cash)[0]).toMatchObject({ app_balance: egp(60_000), statement_on: '2026-12-10' })
  })

  it('is one the account knows, and not one to come', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.cash), api)
    await type(view, '700')
    await view.fill({ statement_on: '2026-12-23' })
    expect(view.wrapper.text()).toContain('This day has not come yet.')
    await view.fill({ statement_on: '2026-11-30' })
    expect(view.wrapper.text()).toContain('The app knows this account since 1 Dec 2026.')
    expect(difference(view)).toBe('')
    await save(view)
    await view.fill({ statement_on: '' })
    await save(view)
    expect(view.wrapper.text()).toContain('Choose a date.')
    expect(api.calls('GET', `/accounts/${ids.cash}/balance`)).toHaveLength(1)
    expect(sent(api, ids.cash)).toEqual([])
  })

  it('never compares with the day before it while its own is on the way, or did not load', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.cash), api)
    await type(view, '700')
    const held = holdAnswers('GET', `/accounts/${ids.cash}/balance`)
    await view.fill({ statement_on: '2026-12-10' })
    expect(view.text('app-balance')).not.toContain('850')
    expect(difference(view)).toBe('')
    await save(view)
    expect(sent(api, ids.cash)).toEqual([])
    held.stop()
    await held.release()
    expect(difference(view)).toContain('EGP 150 less')

    api.on('GET', '/accounts/*/balance', fail(500, 'server_error'))
    await view.fill({ statement_on: '2026-12-11' })
    expect(view.has('error-state')).toBe(true)
    expect(difference(view)).toBe('')
    expect(view.field('statement_balance')).toBe('700')
  })

  it('has its error state, and loads again', async () => {
    const api = new TransactionsApi()
    let isDown = true
    const { handle } = api
    api.handle = (method, url, ...rest) => (isDown && url.includes(`/accounts/${ids.cash}/balance`) ? { ...fail(500, 'server_error'), headers: {} } as ReturnType<typeof handle> : handle.call(api, method, url, ...rest))
    const view = await openPage(check(ids.cash), api)
    expect(view.has('check-form')).toBe(false)
    isDown = false
    await view.retry()
    expect(view.text('app-balance')).toContain('850')
    expect(document.activeElement).not.toBe(document.body)
  })
})

describe('when it does not go through', () => {
  it('shows the new difference when the balance moved, and waits for the person', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.cash), api)
    await type(view, '970')
    api.accounts = api.accounts.map((item) => (item.id === ids.cash ? { ...item, current_balance: egp(95_000) } : item))
    await save(view)
    expect(view.text('balance-changed')).toContain('nothing was recorded')
    expect(view.text('app-balance')).toContain('950')
    expect(difference(view)).toContain('EGP 20 more')
    expect(view.has('form-error')).toBe(false)
    expect(sent(api, ids.cash)).toHaveLength(1)
    expect(document.activeElement).not.toBe(document.body)
    await save(view)
    await arrive(account(ids.cash))
    expect(sent(api, ids.cash)[1]).toMatchObject({ statement_balance: egp(97_000), app_balance: egp(95_000) })
    expect(new Set(keys(api, ids.cash)).size).toBe(2)
    expect(view.text('account-figure')).toContain('970')
  })

  it('records it once over a lost answer', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.cash), api)
    await type(view, '970')
    const lost = loseAnswers('POST', route(ids.cash))
    await save(view)
    lost.stop()
    expect(view.text('unsure')).toContain('it may be recorded')
    expect(view.get('look-in-list').attributes('href')).toBe(account(ids.cash))
    // What is compared with stays, or the same would be something new.
    expect(difference(view)).toContain('EGP 120 more')
    await save(view)
    await arrive(account(ids.cash))
    expect(new Set(keys(api, ids.cash)).size).toBe(1)
    expect(api.checks[ids.cash]).toHaveLength(1)
    expect(view.text('account-figure')).toContain('970')
  })

  it('cannot record it twice with another amount after a lost answer', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.cash), api)
    await type(view, '970')
    const lost = loseAnswers('POST', route(ids.cash))
    await save(view)
    lost.stop()
    await type(view, '980')
    await save(view)
    expect(view.has('balance-changed')).toBe(true)
    expect(difference(view)).toContain('EGP 10 more')
    expect(view.has('unsure')).toBe(false)
  })

  it('offers no form while the last correction waits, and leads to it', async () => {
    const api = new TransactionsApi()
    api.checks = { [ids.cash]: data.checks }
    const view = await openPage(check(ids.cash), api)
    expect(view.has('check-form')).toBe(false)
    expect(plain(view.text('check-waiting'))).toContain('You checked the balance of 21 Dec 2026, and the correction of EGP 120 is not in the balance yet.')
    expect(view.get('waiting-correction').attributes('href')).toBe(`/en/app/transactions/${data.checks[0]!.adjustment!.transaction_id}`)
    api.checks = {}
    await view.press('look-again')
    expect(view.has('check-form')).toBe(true)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('keeps what was typed when a correction turns out to wait', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.cash), api)
    await type(view, '970')
    api.checks = { [ids.cash]: data.checks }
    await save(view)
    expect(view.has('check-waiting')).toBe(true)
    expect(document.activeElement).not.toBe(document.body)
    api.checks = {}
    await view.press('look-again')
    expect(view.field('statement_balance')).toBe('970')
  })

  it('leads to the correction also when the rest about it does not load', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.cash), api)
    await type(view, '970')
    api.on('POST', '/accounts/*/reconcile', fail(409, 'adjustment_pending', { transaction_id: ids.unknown }))
    api.on('GET', '/accounts/*/balance', fail(500, 'server_error'))
    await save(view)
    expect(view.get('waiting-correction').attributes('href')).toBe(`/en/app/transactions/${ids.unknown}`)
  })

  it('says that the correction waits for an approval', async () => {
    const api = new TransactionsApi()
    api.holdsCorrections = true
    const view = await openPage(check(ids.cash), api)
    await type(view, '970')
    await save(view)
    await arrive(account(ids.cash))
    expect(view.toasts()).toContain('The correction waits for approval before it counts.')
    expect(view.text('account-figure')).toContain('850')
    expect(rows(view)[0]).toContain('Waiting, not in the balance yet')
  })

  it('asks for a rate only when the API has none', async () => {
    const api = new TransactionsApi([...everyKey, 'multi_currency.view'])
    const refused = fail(422, 'exchange_rate_missing', { base: 'USD', quote: 'EGP', on: '2026-12-22' })
    api.on('POST', '/accounts/*/reconcile', ({ body }) => (body?.fx_typed ? { status: 201, body: { data: data.check({ adjustment: { transaction_id: ids.unknown, status: 'posted' } }) } } : refused))
    const view = await openPage(check(ids.dollars), api)
    await type(view, '1300')
    expect(view.has('entry-rate')).toBe(false)
    await save(view)
    expect(view.has('entry-rate')).toBe(true)
    await save(view)
    expect(sent(api, ids.dollars)).toHaveLength(1)
    expect(focused()).toBe('fx_rate')
    await view.fill({ fx_rate: '50.5' })
    await save(view)
    await arrive(account(ids.dollars))
    expect(sent(api, ids.dollars)[1]).toMatchObject({ fx_typed: { rate: '50.5', per: 'USD' } })
  })

  it('shows refusals at their fields, and others over the buttons', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.cash), api)
    await type(view, '970')
    api.on('POST', '/accounts/*/reconcile', fail(422, 'validation_failed', { fields: { note: ['Too odd.'] } }))
    await save(view)
    expect(view.wrapper.text()).toContain('Too odd.')
    expect(focused()).toBe('note')
    api.on('POST', '/accounts/*/reconcile', fail(422, 'balance_out_of_range', { currency: 'EGP' }))
    await save(view)
    expect(view.text('form-error')).toContain('the balance of the account would be too large')
  })

  it('goes away with the right to do it, and says what became of the typed amount', async () => {
    const api = new TransactionsApi()
    const view = await openPage(check(ids.cash), api)
    await type(view, '970')
    api.accounts = api.accounts.map((item) => ({ ...item, is_archived: true }))
    api.on('POST', '/accounts/*/reconcile', fail(409, 'account_is_archived'))
    await save(view)
    expect(view.text('no-check')).toContain('archived')
    expect(view.toasts()).toContain('What you typed was not saved.')
  })
})

it('asks before a typed amount is left behind', async () => {
  const view = await openPage(check(ids.cash), new TransactionsApi())
  await type(view, '970')
  await view.press('check-cancel')
  expect(view.path()).toBe(check(ids.cash))
  await view.inDialog('confirm')
  await arrive(account(ids.cash))
})

it('leads nobody back into a workspace they left', async () => {
  const api = new TransactionsApi()
  const view = await openPage(check(ids.cash), api)
  await type(view, '970')
  const held = holdAnswers('POST', route(ids.cash))
  void save(view)
  await settle()
  await toShop()
  const at = view.path()
  await held.release()
  held.stop()
  expect(view.path()).toBe(at)
  expect(view.toasts()).not.toContain('recorded')
  expect(api.calls('POST', route(ids.cash)).every((call) => call.headers['x-workspace-id'] === shell.ids.personal)).toBe(true)
})

describe('the earlier checks', () => {
  it('say what was there, how far off the app was, and what became of the correction', async () => {
    const api = new TransactionsApi()
    api.checks = { [ids.cash]: data.checks }
    const view = await openPage(account(ids.cash), api)
    const [waiting, cancelled, recorded, matched] = rows(view)
    expect(waiting).toContain('EGP 120 more than the app had')
    expect(waiting).toContain('Waiting, not in the balance yet')
    expect(waiting).toMatch(/EGP ?970$/)
    expect(cancelled).toContain('Counted twice')
    expect(cancelled).toContain('Cancelled')
    expect(recorded).toContain('EGP 50 less than the app had')
    expect(recorded).not.toMatch(/Waiting|Cancelled/)
    expect(matched).toContain('It matched')
    expect(matched).not.toContain('Correction')
    expect(view.wrapper.findAll('[data-check-id] a').map((link) => link.attributes('href'))).toEqual(data.checks.slice(0, 3).map((item) => `/en/app/transactions/${item.adjustment!.transaction_id}`))
  })

  it('have no way to a transaction for who may not see those', async () => {
    const api = new TransactionsApi(['accounts.view'])
    api.checks = { [ids.cash]: [data.checks[1]!, data.check({ difference: egp(100), statement_balance: egp(85_100) })] }
    const view = await openPage(account(ids.cash), api)
    expect(view.wrapper.findAll('[data-check-id] a')).toHaveLength(0)
    expect(rows(view)[0]).toContain('Cancelled')
    expect(rows(view)[1]).toContain('The correction was deleted')
  })

  it('come page by page, with the focus on the first new one', async () => {
    const api = new TransactionsApi()
    api.checks = { [ids.cash]: Array.from({ length: 12 }, (_, n) => data.check({ id: `${ids.cash.slice(0, 24)}${String(n + 10)}` })) }
    const view = await openPage(account(ids.cash), api)
    expect(rows(view)).toHaveLength(10)
    await view.press('load-more')
    expect(rows(view)).toHaveLength(12)
    expect(document.activeElement).toBe(view.wrapper.findAll('[data-check-id]')[10]!.element)
  })

  it('have words for none, and load again after a failure', async () => {
    const api = new TransactionsApi()
    let isDown = true
    const { handle } = api
    api.handle = (method, url, ...rest) => (isDown && url.includes('/reconciliations') ? { ...fail(500, 'server_error'), headers: {} } as ReturnType<typeof handle> : handle.call(api, method, url, ...rest))
    const view = await openPage(account(ids.cash), api)
    expect(view.has('account-balance')).toBe(true)
    isDown = false
    await view.retry()
    expect(view.text('no-checks')).toBe('The balance was not checked yet.')
  })
})

it('speaks Arabic', async () => {
  const api = new TransactionsApi()
  api.checks = { [ids.cash]: data.checks.slice(1) }
  const view = await openPage(`/app/accounts/${ids.cash}/check`, api)
  expect(view.text('page-title')).toBe('طابق الرصيد')
  await type(view, '970')
  expect(difference(view)).toContain('أكثر مما في التطبيق بـ 120 ج.م')
  await save(view)
  await arrive(`/app/accounts/${ids.cash}`)
  expect(view.text('account-checks')).toContain('المطابقات السابقة')
})
