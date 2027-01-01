import { beforeEach, describe, expect, it } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import { arrive, holdAnswers, leave, loseAnswers, onFixtureDay, openPage as open, toShop, type Page } from '../../transactions/tests/support/view'
import * as data from './fixtures/people'
import { everyKey, PeopleApi, viewer } from './support/people-api'
import { wordsOf } from './support/words'

// Who owes whom, lending and borrowing, and one loan, under /app/people.
isolateTests()
beforeEach(onFixtureDay)

const { ids, egp, usd } = data
const path = '/en/app/people'
const bare = (text: string) => text.replace(/[\u2066-\u2069]/g, '')
async function openPage(where: string, api: PeopleApi) {
  const view = await open(where, api)
  return {
    ...view,
    text: (testId: string) => wordsOf(view.get(testId).element),
    person: (id: string, direction = 'receivable') => wordsOf(view.wrapper.get(`[data-person-id="${id}"][data-direction="${direction}"]`).element),
    people: () => view.wrapper.findAll('[data-person-id]').map((row) => `${row.attributes('data-direction')} ${row.attributes('data-person-id')}`),
    choose: (name: string) => view.pick(view.get('contact-picker').element, name, true),
  }
}
const without = (...keys: string[]) => new PeopleApi(everyKey.filter((key) => !keys.includes(key)))

describe('who owes whom', () => {
  it('has both sums, both lists, and the story of each', async () => {
    const view = await openPage(path, new PeopleApi())
    expect(view.text('people-totals')).toBe('They owe you EGP 3,900 You owe EGP 5,000')
    expect(view.people()).toEqual([`receivable ${ids.karim}`, `receivable ${ids.sara}`, `receivable ${ids.youssef}`, `payable ${ids.hany}`])
    expect(view.person(ids.karim)).toBe('K Karim You lent 5,000, paid back 2,000 EGP 3,000 by 1 Feb 2027')
    expect(view.person(ids.sara)).toBe('S Sara Dinner by the Nile EGP 450')
    expect(view.person(ids.hany, 'payable')).toContain('You borrowed 8,000, paid back 3,000')
    expect(view.text('not-counted')).toContain('does not count as spending or income')
    // A person opens on the page of the contact, where each loan and split, the payments and the history are.
    expect(view.wrapper.get(`[data-person-id="${ids.karim}"] a`).attributes('href')).toBe(`/en/app/contacts/${ids.karim}`)
    expect(view.get('lend').attributes('href')).toBe('/en/app/people/lend')
    expect(view.get('split').attributes('href')).toBe('/en/app/shared-expenses/new')
  })

  it('puts whoever owes and is owed in both, names what differs, and marks what is late', async () => {
    const api = new PeopleApi()
    const [loan, share] = api.contactsApi.dues
    api.contactsApi.dues = [
      { ...loan!, is_overdue: true, due_on: '2026-12-01' },
      { ...share!, id: '01jx1', contact: loan!.contact },
      { ...share!, id: '01jx2', contact: loan!.contact, amount: usd(1000), remaining: usd(1000), settled: usd(0), title: 'Taxi' },
      { ...loan!, id: '01jx3', direction: 'payable', settled: egp(0), remaining: egp(500_000), due_on: null },
    ]
    const view = await openPage(path, api)
    expect(view.people()).toEqual([`receivable ${ids.karim}`, `payable ${ids.karim}`])
    const row = view.person(ids.karim)
    // Amounts of different currencies stand by themselves.
    expect(row).toContain('EGP 3,450')
    expect(row).toMatch(/USD 10|\$ ?10/)
    expect(row).toContain('late since 1 Dec 2026')
    expect(row).toMatch(/You lent EGP 5,000, paid back EGP 2,000 and 2 more/)
    expect(view.person(ids.karim, 'payable')).toContain('You borrowed 5,000')
    expect(view.text('converted')).toContain("today's rates")
  })

  const sar = (amount: number) => ({ amount, currency: 'SAR' })
  const inRiyals = (directions: string[], api = new PeopleApi()) => {
    api.contactsApi.dues = api.contactsApi.dues.filter((due) => due.kind === 'loan' && directions.includes(due.direction)).map((due) => ({ ...due, amount: sar(75_000), remaining: sar(75_000), settled: sar(0), waiting: sar(0), status: 'open' }))
    return api
  }

  it('says that there is no total where nothing has a rate, and no zero', async () => {
    const view = await openPage(path, inRiyals(['receivable', 'payable']))
    expect(view.text('people-totals')).toBe('They owe you No total: no exchange rate for SAR You owe No total: no exchange rate for SAR')
    expect(view.has('unconverted')).toBe(false)
    expect(view.person(ids.karim)).toContain('SAR 750')
  })

  it('keeps the zero of who owes nobody', async () => {
    const view = await openPage(path, inRiyals(['receivable']))
    expect(view.text('people-totals')).toBe('They owe you No total: no exchange rate for SAR You owe EGP 0')
  })

  it('keeps a total that is only a part, and says what is missing', async () => {
    const api = new PeopleApi()
    api.contactsApi.dues = [...api.contactsApi.dues, { ...api.contactsApi.dues[0]!, id: '01jx9', amount: sar(75_000), remaining: sar(75_000), settled: sar(0) }]
    const view = await openPage(path, api)
    expect(view.text('people-totals')).toBe('They owe you EGP 3,900 You owe EGP 5,000')
    expect(view.text('unconverted')).toContain('Not in the total: SAR')
  })

  it('goes on when there are more, and gives the focus to the first new one', async () => {
    const api = new PeopleApi()
    const [loan] = api.contactsApi.dues
    api.contactsApi.dues = Array.from({ length: 27 }, (_, at) => ({ ...loan!, id: `01jx${at}`, contact: { id: `01jp${at}`, name: `Person ${at}` } }))
    const view = await openPage(path, api)
    expect(view.people()).toHaveLength(25)
    // The other list may still have somebody.
    expect(view.text('people-payable')).toContain('Further down the list')
    await view.press('load-more')
    expect(view.people()).toHaveLength(27)
    expect(document.activeElement?.closest('[data-person-id]')?.getAttribute('data-person-id')).toBe('01jp25')
    expect(view.text('people-payable')).toContain('You owe nobody anything.')
  })

  it('says so when nothing is open, and offers to write something down', async () => {
    const api = new PeopleApi()
    api.contactsApi.dues = []
    const view = await openPage(path, api)
    expect(view.text('people-empty')).toContain('Did you lend or borrow money?')
    expect(view.wrapper.get('[data-testid="people-empty"] a').attributes('href')).toBe('/en/app/people/lend')
  })

  it('has nothing to do for who may only look, and nowhere to go without contacts', async () => {
    const view = await openPage(path, viewer())
    expect(view.has('lend')).toBe(false)
    expect(view.has('split')).toBe(false)
    expect(view.people()).toHaveLength(4)
  })

  it('does not lead to contacts when those may not be seen', async () => {
    const view = await openPage(path, without('contacts.view'))
    expect(view.wrapper.find(`[data-person-id="${ids.karim}"] a`).exists()).toBe(false)
  })

  it('is closed without the right to see what is owed', async () => {
    const api = without('dues.view')
    const view = await openPage(path, api)
    expect(view.wrapper.text()).not.toContain('Karim')
    expect(view.has('lend')).toBe(false)
    expect(api.calls('GET', '/people-balances')).toHaveLength(0)
  })

  it('tries again after an error', async () => {
    const api = new PeopleApi()
    const page = api.handle('GET', '/api/v1/people-balances', {}, null).body
    let isDown = true
    api.on('GET', '/people-balances', () => (isDown ? fail(500, 'server_error') : ok(page)))
    const view = await openPage(path, api)
    expect(view.has('people-totals')).toBe(false)
    isDown = false
    await view.retry()
    expect(view.people()).toHaveLength(4)
  })

  it('shows nothing of one workspace in the next, also when an answer comes late', async () => {
    const api = new PeopleApi()
    const [loan] = api.contactsApi.dues
    api.contactsApi.dues = Array.from({ length: 27 }, (_, at) => ({ ...loan!, id: `01jx${at}`, contact: { id: `01jp${at}`, name: `Person ${at}` } }))
    const view = await openPage(path, api)
    const held = holdAnswers('GET', '/people-balances')
    await view.press('load-more')
    held.stop()
    api.contactsApi.dues = []
    await toShop()
    await held.release()
    expect(view.people()).toEqual([])
  })
})

describe('lending and borrowing', () => {
  const lend = `${path}/lend`
  const fill = async (view: Awaited<ReturnType<typeof openPage>>, amount = '5,000') => {
    await view.choose('Karim')
    await view.fill({ amount })
  }

  it('records it with the money, and says before what happens', async () => {
    const api = new PeopleApi()
    const view = await openPage(lend, api)
    expect(view.text('happens')).toContain('Fill in how much, and with whom.')
    await fill(view)
    expect(view.accountName('account')).toBe('Pocket')
    expect(view.text('happens')).toBe('What happens Pocket goes down by EGP 5,000. Karim owes you EGP 5,000 until it is paid back, all at once or in parts. It does not count as spending.')
    await view.fill({ due_on: '2027-02-01', notes: 'For the car repair' })
    await view.submit('loan-form')
    expect(api.calls('POST', '/loans')[0]!.body).toEqual({ direction: 'lent', contact_id: ids.karim, amount: egp(500_000), due_on: '2027-02-01', notes: 'For the car repair', account_id: accountIds.cash, occurred_on: '2026-12-22' })
    expect(api.calls('POST', '/loans')[0]!.headers['idempotency-key']).toBeTruthy()
    await arrive(path)
    expect(bare(view.toasts())).toContain('What Karim owes you is in the list.')
    expect(view.person(ids.karim)).toContain('You lent 10,000, paid back 2,000')
  })

  it('turns round when it is borrowed', async () => {
    const api = new PeopleApi()
    const view = await openPage(`${lend}?direction=borrowed`, api)
    await fill(view, '100')
    expect(view.wrapper.text()).toContain('From whom?')
    expect(view.text('happens')).toContain('Pocket goes up by EGP 100. You owe Karim EGP 100 until you pay it back, all at once or in parts. It does not count as income.')
    await view.submit('loan-form')
    expect(api.calls('POST', '/loans')[0]!.body).toMatchObject({ direction: 'borrowed' })
  })

  it('writes an old loan down without an account, in any currency', async () => {
    const api = new PeopleApi()
    const view = await openPage(lend, api)
    await fill(view, '70')
    await view.wrapper.get('input[name="old"]').setValue(true)
    await settle()
    expect(view.has('account-picker')).toBe(false)
    expect(view.wrapper.find('[name="occurred_on"]').exists()).toBe(false)
    expect(view.text('happens')).toContain('No balance changes. It is only written down.')
    await view.submit('loan-form')
    // The API takes nothing of a transaction then.
    expect(api.calls('POST', '/loans')[0]!.body).toEqual({ direction: 'lent', contact_id: ids.karim, amount: egp(7_000) })
  })

  it('can only be written down by who may not record transactions', async () => {
    const view = await openPage(lend, without('transactions.create'))
    expect(view.text('only-old')).toContain('you may not record money')
    expect(view.wrapper.find('input[name="old"]').exists()).toBe(false)
    expect(view.has('account-picker')).toBe(false)
  })

  it('says what is missing, at the first of them', async () => {
    const api = new PeopleApi()
    const view = await openPage(lend, api)
    await view.fill({ occurred_on: '2027-01-05' })
    await view.submit('loan-form')
    expect(view.wrapper.text()).toContain('Choose a person.')
    expect(view.wrapper.text()).toContain('Write the amount.')
    expect(view.wrapper.text()).toContain('This day has not come yet.')
    expect(document.activeElement).toBe(view.get('contact-picker').element)
    expect(api.calls('POST', '/loans')).toHaveLength(0)
  })

  it('asks for the rate of an account in another currency when there is none', async () => {
    const api = new PeopleApi()
    const view = await openPage(lend, api)
    await fill(view, '10')
    await view.account('account', 'Dollars')
    api.on('POST', '/loans', fail(422, 'exchange_rate_missing'))
    await view.submit('loan-form')
    expect(api.calls('POST', '/loans')[0]!.body).toMatchObject({ amount: usd(1000), account_id: accountIds.dollars })
    expect(view.text('form-error')).toBeTruthy()
  })

  it.each([
    ['loan_needs_approval', 409, 'wants an approval for this amount first'],
    ['contact_is_archived', 409, 'archived'],
  ])('says why it is refused: %s', async (code, status, words) => {
    const api = new PeopleApi()
    const view = await openPage(lend, api)
    await fill(view)
    api.on('POST', '/loans', fail(status, code))
    await view.submit('loan-form')
    expect(view.text('form-error')).toContain(words)
    expect(view.field('amount')).toBe('5,000')
  })

  it('says that it may be recorded when no answer comes, and does not do it twice', async () => {
    const api = new PeopleApi()
    const view = await openPage(lend, api)
    await fill(view)
    const lost = loseAnswers('POST', '/loans')
    await view.submit('loan-form')
    lost.stop()
    expect(view.text('unsure')).toContain('it may be recorded')
    await view.submit('loan-form')
    await arrive(path)
    const calls = api.calls('POST', '/loans')
    expect(new Set(calls.map((call) => call.headers['idempotency-key'])).size).toBe(1)
    expect(api.contactsApi.dues).toHaveLength(5)
  })

  it('tells the others only what they see of a private account', async () => {
    const api = new PeopleApi()
    const view = await openPage(lend, api)
    await view.account('account', 'Savings')
    // Nobody else is in this workspace.
    expect(view.has('others-see')).toBe(false)
  })

  it('says it in a workspace of more than one', async () => {
    const api = new PeopleApi()
    const own = api.capabilities[shell.ids.personal]!
    api.capabilities[shell.ids.personal] = { ...own, limits: { ...own.limits, members: { used: 2, limit: 5, period: null } } }
    const view = await openPage(lend, api)
    await view.account('account', 'Savings')
    expect(view.text('others-see')).toContain('but not the account')
    await view.account('account', 'Pocket')
    expect(view.has('others-see')).toBe(false)
  })

  it('asks before what is typed is lost', async () => {
    const view = await openPage(lend, new PeopleApi())
    await view.fill({ amount: '5' })
    await leave(path)
    expect(view.path()).toBe(lend)
    expect(view.wrapper.find('dialog[open]').exists()).toBe(true)
  })

  it('is closed to who may not', async () => {
    expect((await openPage(lend, viewer())).has('loan-form')).toBe(false)
  })
})

describe('one loan', () => {
  const of = (id: string) => `${path}/loans/${id}`
  const unpaid = () => {
    const api = new PeopleApi()
    api.contactsApi.dues = api.contactsApi.dues.map((due) => (due.id === ids.lent ? { ...due, settled: egp(0), remaining: due.amount, status: 'open', payments: [] } : due))
    return api
  }
  const confirm = async (view: Page) => {
    await view.press('loan-undo')
    await view.inDialog('confirm')
  }

  it('has what is left, how it was recorded, and what was paid back', async () => {
    const view = await openPage(of(ids.lent), new PeopleApi())
    expect(view.text('loan-direction')).toBe('Karim owes you')
    expect(view.text('loan-remaining')).toBe('EGP 3,000')
    expect(view.get('loan-transaction').attributes('href')).toBe(`/en/app/transactions/${ids.lentMoney}`)
    expect(view.wrapper.findAll('[data-payment-id]')).toHaveLength(1)
    expect(view.get('loan-pay').text()).toBe('Paid back')
    expect(view.get('loan-pay').attributes('href')).toBe(`/en/app/dues/${ids.lent}/pay`)
    expect(view.get('loan-edit').attributes('href')).toBe(`/en/app/dues/${ids.lent}/edit`)
    // Something is paid back: it says why it stays.
    expect(view.has('loan-undo')).toBe(false)
    expect(view.has('loan-moved')).toBe(false)
    expect(view.text('why-not')).toContain('something was paid back')
  })

  it('says when no account was touched, or one that is hidden', async () => {
    const api = new PeopleApi()
    expect((await openPage(of(ids.borrowed), api)).text('loan-account')).toContain('None: no balance changed')
  })

  it('does not tell anything of a hidden account', async () => {
    const api = unpaid()
    api.hiddenLoans.add(ids.lent)
    const view = await openPage(of(ids.lent), api)
    expect(view.text('loan-account')).toContain('An account you cannot see')
    expect(view.text('why-not')).toContain('Ask the person who recorded it')
  })

  const edit = (id: string) => `/en/app/dues/${id}/edit`
  const changed = () => {
    const api = unpaid()
    api.contactsApi.dues = api.contactsApi.dues.map((due) => (due.id === ids.lent ? { ...due, amount: egp(600_000), remaining: egp(600_000) } : due))
    return api
  }

  it('says that a new amount changes what is owed and no balance, and keeps the rest', async () => {
    const api = unpaid()
    const view = await openPage(edit(ids.lent), api)
    expect(view.text('due-fixed')).toContain('the transaction and the balance of the account stay as they are')
    expect(view.get('contact-picker').attributes('disabled')).toBeDefined()
    await view.fill({ amount: '6,000' })
    await view.submit('due-form')
    expect(api.calls('PATCH', `/dues/${ids.lent}`)[0]!.body).toEqual({ amount: egp(600_000) })
  })

  it('says nothing of an account in the form of an old loan', async () => {
    const view = await openPage(edit(ids.borrowed), new PeopleApi())
    expect(view.has('due-form')).toBe(true)
    expect(view.wrapper.text()).not.toContain('recorded in an account')
  })

  it('shows what moved when the amount was changed later, until that is cancelled', async () => {
    const view = await openPage(of(ids.lent), changed())
    expect(view.text('loan-moved')).toBe('EGP 5,000 left the account when it was recorded. The amount owed was changed later, and the balance stayed as it was.')
    await confirm(view)
    expect(view.has('loan-moved')).toBe(false)
  })

  it('is cancelled after asking', async () => {
    const api = unpaid()
    const view = await openPage(of(ids.lent), api)
    await confirm(view)
    expect(api.calls('POST', `/loans/${ids.lent}/cancel`)).toHaveLength(1)
    expect(view.toasts()).toContain('The loan is cancelled.')
    expect(view.text('due-status')).toContain('Cancelled')
    expect(view.has('loan-undo')).toBe(false)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('says why it is refused, with what is there now', async () => {
    const api = unpaid()
    const view = await openPage(of(ids.lent), api)
    api.contactsApi.dues = new PeopleApi().contactsApi.dues
    await confirm(view)
    expect(view.text('cancel-error')).toContain('Something was paid of this amount')
    expect(view.text('loan-remaining')).toBe('EGP 3,000')
  })

  it('asks without saying which way the money goes, for borrowed money leaves', async () => {
    const api = unpaid()
    api.contactsApi.dues = api.contactsApi.dues.map((due) => (due.id === ids.borrowed ? { ...due, settled: egp(0), remaining: due.amount, status: 'open', payments: [] } : due))
    api.moved.set(ids.borrowed, ids.lentMoney)
    const view = await openPage(of(ids.borrowed), api)
    await view.press('loan-undo')
    expect(view.wrapper.get('dialog[open]').text()).toContain('The balance goes back to what it was')
  })

  it('knows that it is cancelled when no answer came', async () => {
    const api = unpaid()
    const view = await openPage(of(ids.lent), api)
    const lost = loseAnswers('POST', `/loans/${ids.lent}/cancel`)
    await confirm(view)
    lost.stop()
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(view.text('due-status')).toContain('Cancelled')
  })

  it('says when it is gone', async () => {
    expect((await openPage(of('01jnothere'), new PeopleApi())).wrapper.text()).toContain('This loan is not here any more.')
  })

  it('has no buttons for a viewer', async () => {
    const view = await openPage(of(ids.borrowed), viewer())
    for (const button of ['loan-pay', 'loan-edit', 'loan-undo', 'why-not']) expect(view.has(button)).toBe(false)
  })
})

describe('on the first page', () => {
  it('has the widget of who owes whom, and the way to lend', async () => {
    const api = new PeopleApi()
    const own = api.capabilities[shell.ids.personal]!
    api.capabilities[shell.ids.personal] = { ...own, widgets: [{ key: 'people_balances', size: 'md' }] }
    const view = await openPage('/en/app', api)
    expect(view.text('people-widget')).toContain('Karim Owes you · You lent 5,000, paid back 2,000')
    expect(view.text('people-widget')).toContain('Hany You owe · You borrowed 8,000')
    expect(view.get('see-all-people').attributes('href')).toBe(path)
    expect(view.wrapper.get('[data-testid="quick-actions"]').html()).toContain('href="/en/app/people/lend"')
  })

  it('says so when what is owed may not be seen', async () => {
    const api = without('dues.view')
    const own = api.capabilities[shell.ids.personal]!
    api.capabilities[shell.ids.personal] = { ...own, widgets: [{ key: 'people_balances', size: 'md' }] }
    expect((await openPage('/en/app', api)).has('people-unseen')).toBe(true)
  })
})
