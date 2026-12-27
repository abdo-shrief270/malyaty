import { beforeEach, describe, expect, it } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import { ids as categoryIds } from '../../categories/tests/fixtures/categories'
import { ids as contactIds } from '../../contacts/tests/fixtures/contacts'
import * as data from './fixtures/transactions'
import { TransactionsApi, viewer } from './support/transactions-api'
import { arrive, go, holdAnswers, loseAnswers, onFixtureDay, openPage, pause, toShop } from './support/view'

// The list under /app/transactions, many at once, and the dashboard widget.
isolateTests()
beforeEach(onFixtureDay)

const { ids } = data
const path = '/en/app/transactions'
const many = (count: number) => Array.from({ length: count }, (_, at) => data.transaction(`01jmany${String(at).padStart(19, '0')}`, data.egp(100 + at), { description: `Entry ${at}` }))

describe('the list', () => {
  it('shows the days with what is in them, and the totals of the API', async () => {
    const view = await openPage(path, new TransactionsApi())
    expect(view.wrapper.findAll('[data-testid="day"] h2').map((day) => day.text())).toEqual(['1 Jan 2027', 'Today, 22 Dec 2026', 'Yesterday, 21 Dec 2026', '20 Dec 2026', '15 Dec 2026'])
    expect(view.rowText(ids.lunch)).toMatch(/Lunch with Omar.*Eating out · Pocket.*EGP ?125\.50/)
    expect(view.rowText(ids.market)).toContain('Split into 2')
    expect(view.wrapper.get('[data-total="income"]').text()).toContain('+18,450.50')
    // 125.50 + 800 + 20 USD at 50
    expect(view.wrapper.get('[data-total="expense"]').text()).toContain('1,925.50')
    expect(view.wrapper.get('[data-total="net"]').text()).toContain('16,525')
  })

  it('marks what came in with a plus, and says of the rest where it stands', async () => {
    const view = await openPage(path, new TransactionsApi())
    expect(view.rowText(ids.salary)).toContain('+18,450.50')
    expect(view.rowText(ids.lunch)).not.toContain('+')
    expect(view.rowText(ids.rent)).toContain('Planned')
    expect(view.rowText(ids.waiting)).toContain('Waiting')
    expect(view.rowText(ids.gift)).toContain('Draft')
    expect(view.rowText(ids.lunch)).not.toMatch(/Recorded|Waiting/)
    // Cancelled ones are there when asked for.
    expect(view.rows()).not.toContain(ids.twice)
    await view.wrapper.get('select[name="status"]').setValue('void')
    await settle()
    expect(view.rowText(ids.twice)).toContain('Cancelled')
    expect(view.has('totals')).toBe(false)
  })

  it('has a transfer once per account, with where it went', async () => {
    const api = new TransactionsApi()
    api.transactions = [...data.transactions, data.hidden]
    const view = await openPage(path, api)
    expect(view.rowText(ids.toSavings)).toContain('Salary · to Savings')
    expect(view.rowText(ids.inSavings)).toMatch(/Savings · from Salary.*Private.*\+1,000/)
    expect(view.rowText(ids.hidden)).toContain("to Another member's private account")
  })

  it('takes its filters from the address, and forgets a value that is none', async () => {
    const api = new TransactionsApi()
    const view = await openPage(`${path}?type=expense&account=${accountIds.cash}&from=2026-12-21&to=0002-01-01&status=paid`, api)
    expect(view.asked()).toEqual({ limit: '25', 'filter[type]': 'expense', 'filter[account_id]': accountIds.cash, 'filter[occurred_on][from]': '2026-12-21' })
    expect(view.rows()).toEqual([ids.lunch, ids.waiting, ids.market])
    expect(view.text('more-filters')).toBe('More filters (2)')
  })

  it('filters with one tap and clears with another, and keeps the address in step', async () => {
    const view = await openPage(path, new TransactionsApi())
    await view.click(view.wrapper.get('[data-type="income"]').element)
    expect(view.rows()).toEqual([ids.salary])
    expect(view.path()).toBe(`${path}?type=income`)
    await view.press('uncategorised')
    expect(view.has('no-match')).toBe(true)
    await view.press('show-all')
    expect(view.path()).toBe(path)
    expect(view.rows()).toHaveLength(9)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('keeps what somebody searches for out of the address, and has it again on the way back', async () => {
    const view = await openPage(path, new TransactionsApi())
    await view.wrapper.get('input[name="search"]').setValue('lamps')
    await pause()
    expect(view.rows()).toEqual([ids.market])
    expect(view.path()).toBe(path)
    await go(`${path}/${ids.market}`)
    await go(path)
    expect(view.rows()).toEqual([ids.market])
    await go('/en/app/accounts')
    await go(path)
    expect(view.rows()).toHaveLength(9)
  })

  it('has the filters again after looking at one', async () => {
    const view = await openPage(`${path}?type=income`, new TransactionsApi())
    await go(`${path}/${ids.salary}`)
    expect(view.get('back').attributes('href')).toBe(`${path}?type=income`)
  })

  it('names a contact and a tag that are in the address by their id', async () => {
    const api = new TransactionsApi()
    const view = await openPage(`${path}?contact=${contactIds.ahmed}&tag=${categoryIds.work}`, api)
    expect((view.get('contact-picker').element as HTMLInputElement).value).toBe(api.contactsApi.contacts[0]!.name)
    expect(view.wrapper.find(`[data-chosen-tag="${categoryIds.work}"]`).exists()).toBe(true)
  })

  it('takes a category off when the type cannot have it', async () => {
    const view = await openPage(`${path}?type=expense&category=${categoryIds.food}`, new TransactionsApi())
    // With what is inside it.
    expect(view.rows()).toEqual([ids.lunch, ids.market])
    await view.click(view.wrapper.get('[data-type="income"]').element)
    expect(view.path()).toBe(`${path}?type=income`)
  })

  it('asks for amounts in the currency of the account', async () => {
    const view = await openPage(`${path}?account=${accountIds.dollars}`, new TransactionsApi())
    await view.wrapper.get('input[name="min"]').setValue('15')
    await pause()
    expect(view.asked()).toMatchObject({ 'filter[amount][currency]': 'USD', 'filter[amount][from]': '1500' })
    expect(view.rows()).toEqual([ids.hosting])
    expect(view.get('add-transaction').attributes('href')).toBe(`${path}/new?account=${accountIds.dollars}`)
  })

  it('does not go through the year 2 while a day is typed', async () => {
    const api = new TransactionsApi()
    const view = await openPage(path, api)
    const asked = api.calls('GET', '/transactions').length
    await view.wrapper.get('input[name="from"]').setValue('0002-01-01')
    await pause()
    expect(api.calls('GET', '/transactions')).toHaveLength(asked)
    await view.wrapper.get('input[name="from"]').setValue('2026-12-22')
    await pause()
    expect(view.asked()).toMatchObject({ 'filter[occurred_on][from]': '2026-12-22' })
  })

  it('goes on with the first new row after "Show more"', async () => {
    const api = new TransactionsApi()
    api.transactions = many(30)
    const view = await openPage(path, api)
    expect(view.rows()).toHaveLength(25)
    await view.press('load-more')
    expect(view.rows()).toHaveLength(30)
    expect(document.activeElement).toBe(view.wrapper.findAll('[data-transaction-id] a')[25]!.element)
  })

  it('leads to the first entry when there is nothing', async () => {
    const api = new TransactionsApi()
    api.transactions = []
    const view = await openPage(path, api)
    expect(view.text('page-title')).toBe('Transactions')
    expect(view.wrapper.text()).toContain('Nothing is recorded here yet.')
    expect(view.wrapper.findAll(`a[href="${path}/new"]`)).toHaveLength(2)
  })

  it('says when it did not load, and tries again', async () => {
    const api = new TransactionsApi().on('GET', '/transactions', fail(500, 'server_error'))
    const view = await openPage(path, api)
    expect(view.has('error-state')).toBe(true)
    api.on('GET', '/transactions', { status: 200, body: { data: data.transactions, meta: { next_cursor: null, totals: { income: data.egp(0), expense: data.egp(0), net: data.egp(0) } } } })
    await view.retry()
    expect(view.rows()).toHaveLength(data.transactions.length)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('shows a member without the right nothing, and asks for nothing', async () => {
    const api = new TransactionsApi(['accounts.view'])
    const view = await openPage(path, api)
    expect(view.has('no-access')).toBe(true)
    expect(api.calls('GET', '/transactions')).toHaveLength(0)
    expect(view.has('add-transaction')).toBe(false)
  })

  it('lets a viewer look, and nothing more', async () => {
    const view = await openPage(path, viewer())
    expect(view.rows()).toHaveLength(9)
    expect(view.has('add-transaction')).toBe(false)
    expect(view.has('start-choosing')).toBe(false)
  })

  it('shows nothing of one workspace in the next, also when an answer comes late', async () => {
    const api = new TransactionsApi()
    const view = await openPage(`${path}?type=expense`, api)
    await view.wrapper.get('input[name="search"]').setValue('lunch')
    await pause()
    const held = holdAnswers('GET', '/transactions')
    await view.click(view.wrapper.get('[data-type="income"]').element)
    api.transactions = []
    await toShop()
    held.stop()
    await go(path)
    while (held.waiting()) await held.release()
    expect(view.rows()).toEqual([])
    expect((view.wrapper.get('input[name="search"]').element as HTMLInputElement).value).toBe('')
    expect(view.asked()).toEqual({ limit: '25' })
  })

  it('reads in Arabic', async () => {
    const view = await openPage('/app/transactions', new TransactionsApi())
    expect(view.text('page-title')).toBe('المعاملات')
    expect(view.rowText(ids.toSavings)).toContain('إلى Savings')
    expect(view.rowText(ids.rent)).toContain('مخطّطة')
  })
})

describe('many at once', () => {
  const choose = async (view: Awaited<ReturnType<typeof openPage>>, ...rows: string[]) => {
    if (!view.has('bulk')) await view.press('start-choosing')
    for (const id of rows) await view.row(id).get('input[type="checkbox"]').setValue(true)
    await settle()
  }
  const bulk = (view: Awaited<ReturnType<typeof openPage>>, action: string) => view.click(view.wrapper.get(`[data-bulk="${action}"]`).element)
  const sent = (api: TransactionsApi) => api.calls('POST', '/transactions/bulk').map((call) => call.body)

  it('gives the chosen ones a category', async () => {
    const api = new TransactionsApi()
    const view = await openPage(path, api)
    await choose(view, ids.lunch, ids.hosting)
    expect(view.text('bulk-count')).toBe('Chosen: 2')
    await bulk(view, 'category')
    await view.pick(view.dialog().get('[data-testid="category-picker"]').element, 'Home')
    await view.inDialog('confirm')
    expect(sent(api)).toEqual([{ ids: [ids.lunch, ids.hosting], action: 'set_category', category_id: categoryIds.home }])
    expect(view.toasts()).toContain('The category is changed: 2.')
    expect(view.rowText(ids.hosting)).toContain('Home')
    expect(view.text('bulk-count')).toBe('Chosen: 0')
    expect(document.activeElement).not.toBe(document.body)
  })

  it('does not offer one category for money spent and received', async () => {
    const view = await openPage(path, new TransactionsApi())
    await choose(view, ids.lunch, ids.salary)
    await bulk(view, 'category')
    expect(view.dialog().get('[data-testid="bulk-kinds"]').text()).toContain('one kind at a time')
    expect(view.dialog().get('[data-testid="confirm"]').attributes('disabled')).toBeDefined()
  })

  it('takes tags off and sets a contact', async () => {
    const api = new TransactionsApi()
    const view = await openPage(path, api)
    await choose(view, ids.lunch)
    await bulk(view, 'tags')
    await view.inDialog('confirm')
    expect(view.dialog().text()).toContain('Choose at least one tag.')
    await view.inDialog('tags-remove')
    await view.pick(view.dialog().get('[data-testid="tag-picker"]').element, 'work', true)
    await view.inDialog('confirm')
    await choose(view, ids.lunch)
    await bulk(view, 'contact')
    await view.pick(view.dialog().get('[data-testid="contact-picker"]').element, api.contactsApi.contacts[1]!.name, true)
    await view.inDialog('confirm')
    expect(sent(api)).toEqual([
      { ids: [ids.lunch], action: 'remove_tags', tag_ids: [categoryIds.work] },
      { ids: [ids.lunch], action: 'set_contact', contact_id: contactIds.delta },
    ])
  })

  it('cancels only with a reason, and asks for the balances again', async () => {
    const api = new TransactionsApi()
    const view = await openPage(path, api)
    await choose(view, ids.lunch, ids.market)
    const before = api.calls('GET', '/accounts').length
    await bulk(view, 'void')
    await view.inDialog('confirm')
    expect(view.dialog().text()).toContain('Write why it is cancelled.')
    expect(sent(api)).toEqual([])
    await view.dialog().get('textarea').setValue('Wrong account')
    await view.inDialog('confirm')
    expect(sent(api)).toEqual([{ ids: [ids.lunch, ids.market], action: 'void', reason: 'Wrong account' }])
    expect(view.rows()).not.toContain(ids.lunch)
    expect(api.calls('GET', '/accounts').length).toBeGreaterThan(before)
  })

  it('says next to each row why nothing was changed, and can leave those out', async () => {
    const api = new TransactionsApi()
    const view = await openPage(path, api)
    await choose(view, ids.lunch, ids.market, ids.toSavings)
    await bulk(view, 'category')
    await view.pick(view.dialog().get('[data-testid="category-picker"]').element, 'Home')
    await view.inDialog('confirm')
    expect(view.text('bulk-refused')).toContain('Nothing was changed.')
    expect(view.row(ids.market).get('[data-testid="row-problem"]').text()).toBe('This one is split over several categories. Change it by itself.')
    expect(view.row(ids.toSavings).get('[data-testid="row-problem"]').text()).toBe('Money you moved has no category.')
    expect(view.row(ids.lunch).find('[data-testid="row-problem"]').exists()).toBe(false)
    expect(document.activeElement).not.toBe(document.body)
    await view.press('leave-out')
    expect(view.text('bulk-count')).toBe('Chosen: 1')
    expect(view.has('bulk-refused')).toBe(false)
  })

  it('records what waited, and says when an approval is needed first', async () => {
    const api = new TransactionsApi()
    api.needsApproval = true
    const view = await openPage(path, api)
    await choose(view, ids.waiting)
    await bulk(view, 'post')
    await view.inDialog('confirm')
    expect(view.toasts()).toContain('still waits')
    api.needsApproval = false
    await choose(view, ids.waiting)
    await bulk(view, 'post')
    await view.inDialog('confirm')
    expect(view.toasts()).toContain('Recorded: 1.')
    expect(api.transactions.find((item) => item.id === ids.waiting)!.status).toBe('posted')
  })

  it('does not lose the choice to a filter without a word', async () => {
    const view = await openPage(path, new TransactionsApi())
    await choose(view, ids.lunch)
    await view.click(view.wrapper.get('[data-type="expense"]').element)
    expect(view.toasts()).toContain('nothing is chosen any more')
    expect(view.text('bulk-count')).toBe('Chosen: 0')
  })

  it('has a new list after a lost answer, and says that it may be done', async () => {
    const api = new TransactionsApi()
    const view = await openPage(path, api)
    await choose(view, ids.gift)
    await bulk(view, 'delete')
    const lost = loseAnswers('POST', '/transactions/bulk')
    await view.inDialog('confirm')
    lost.stop()
    expect(view.text('bulk-unsure')).toContain('it may have been done')
    expect(view.rows()).not.toContain(ids.gift)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('offers what the chosen ones allow, up to a hundred of them', async () => {
    const api = new TransactionsApi()
    const [own, other] = [data.transaction(ids.lunch, data.egp(1)), data.transaction(ids.market, data.egp(1), { can: data.nothing })]
    api.transactions = [own, other]
    const view = await openPage(path, api)
    await choose(view, ids.market)
    expect(view.has('bulk-nothing')).toBe(true)
    await choose(view, ids.lunch)
    expect(view.wrapper.findAll('[data-bulk]').map((button) => button.attributes('data-bulk'))).toEqual(['category', 'tags', 'contact', 'void'])
    await view.press('bulk-close')
    expect(document.activeElement).toBe(view.get('start-choosing').element)
  })

  it('refuses more than a hundred before sending', async () => {
    const api = new TransactionsApi()
    api.transactions = many(110)
    const view = await openPage(path, api)
    for (let at = 0; at < 4; at++) await view.press('load-more')
    await view.press('start-choosing')
    await view.press('bulk-all')
    expect(view.text('bulk-too-many')).toContain('100')
    expect(view.wrapper.find('[data-bulk]').exists()).toBe(false)
  }, 20_000)
})

describe('on the dashboard', () => {
  it('shows the last ones with their day, and the three quick actions', async () => {
    const api = new TransactionsApi()
    const view = await openPage('/en/app', api)
    await arrive('/en/app')
    expect(view.rows()).toHaveLength(5)
    expect(view.rowText(ids.lunch)).toContain('today · Eating out · Pocket')
    expect(view.wrapper.findAll('[data-quick-action]').map((action) => action.attributes('href'))).toEqual(['expense', 'income', 'transfer'].map((type) => `${path}/new?type=${type}`))
    expect(view.get('see-all').attributes('href')).toBe(path)
  })

  it('leads to the first entry', async () => {
    const api = new TransactionsApi()
    api.transactions = []
    const view = await openPage('/en/app', api)
    expect(view.get('recent-transactions').find(`a[href="${path}/new"]`).exists()).toBe(true)
  })

  it('has nothing of a member who may not see transactions', async () => {
    const api = new TransactionsApi(['accounts.view'])
    const view = await openPage('/en/app', api)
    expect(view.has('recent-transactions')).toBe(false)
    expect(api.capabilities[shell.ids.personal]!.quick_actions).toEqual([])
  })
})
