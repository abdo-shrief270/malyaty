import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import { transaction } from '../../transactions/tests/fixtures/transactions'
import { arrive, holdAnswers, leave, loseAnswers, onFixtureDay, openPage, pause, toShop } from '../../transactions/tests/support/view'
import * as data from './fixtures/cards'
import { CardsApi, everyKey, viewer } from './support/cards-api'

// Credit cards: one of them, the list, what the bank agreed on, paying, buying in instalments, what the bank took, rewards, the widget.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids, egp } = data
type View = Awaited<ReturnType<typeof openPage>>
const bare = (text: string) => text.replace(/[\u2066-\u2069]/g, '').replace(/\u00a0/g, ' ').replace(/\s+/g, ' ')
const text = (view: View, testId: string) => bare(view.text(testId))
const page = `/en/app/cards/${ids.gold}`
const isOpen = (view: View) => view.wrapper.find('dialog[open]').exists()
const settingsAddress = `/accounts/${ids.gold}/card`

describe('a card', () => {
  it('says what is to pay, what is left of the limit, and what is in instalments', async () => {
    const api = new CardsApi()
    const view = await openPage('/en/app/cards', api)
    expect(view.text('page-title')).toBe('Gold card')
    expect(text(view, 'card-to-pay')).toContain('To pay by 5 January')
    expect(text(view, 'card-to-pay')).toMatch(/EGP ?3,000/)
    expect(text(view, 'card-to-pay')).toContain('in 14 days. The least you can pay is EGP 150')
    expect(text(view, 'card-limit')).toContain('Your limit is EGP 50,000')
    for (const [figure, amount] of [['used', '3,750.25'], ['kept', '9,000'], ['available', '37,249.75']]) expect(bare(view.wrapper.get(`[data-figure="${figure}"]`).text())).toContain(amount)
    expect(text(view, 'card-instalments')).toContain('3 of 12 paid')
    expect(text(view, 'card-instalments')).toContain('EGP 9,000 left, until September')
    expect(text(view, 'card-instalments')).not.toContain('Oven')
    expect(Object.fromEntries(api.calls('GET', '/scheduled-items')[0]!.query)).toMatchObject({ 'filter[kind]': 'card_installment', 'filter[account_id]': ids.gold })
    expect(view.has('back')).toBe(false)
    expect(view.has('card-rewards')).toBe(false)
  })

  it('has its statements, and says where what an older one left open went', async () => {
    const view = await openPage(page, new CardsApi())
    const rows = view.wrapper.findAll('[data-statement-id]').map((row) => bare(row.text()))
    expect(rows[0]).toMatch(/^December ?due 5 Jan ?EGP ?3,000 ?To pay$/)
    expect(rows[1]).toMatch(/^November ?what was left is in the next one ?EGP ?5,250 ?Moved on$/)
    expect(rows[2]).toMatch(/^October ?paid 4 Nov ?EGP ?7,100 ?Paid$/)
    expect(rows[3]).toMatch(/^September ?nothing was to pay ?EGP ?0 ?Paid$/)
  })

  it('has what was bought since the last statement, and not what came onto it', async () => {
    const api = new CardsApi()
    const card = { account: { id: ids.gold, name: 'Gold card', type: 'credit_card' as const } }
    api.transactions = [
      transaction('01jtxnbought00000000000001', egp(33_000), { ...card, description: 'Pharmacy', occurred_on: '2026-12-20' }),
      transaction('01jtxnbought00000000000002', egp(500_000), { ...card, type: 'transfer', direction: 'in', occurred_on: '2026-12-19' }),
      transaction('01jtxnbought00000000000003', egp(99_000), { ...card, description: 'Before', occurred_on: '2026-12-10' }),
    ]
    api.cards = [data.card({ open_period: { ...data.gold.open_period!, estimated_cashback: egp(750) } })]
    const view = await openPage(page, api)
    expect(view.rows()).toEqual(['01jtxnbought00000000000001'])
    expect(Object.fromEntries(api.calls('GET', '/transactions')[0]!.query)).toMatchObject({ 'filter[direction]': 'out', 'filter[status]': 'posted', limit: '5' })
    expect(text(view, 'card-spending')).toContain('Pharmacy')
    expect(text(view, 'card-spent')).toContain('750.25')
    expect(text(view, 'card-cashback')).toContain('EGP 7.50')
    expect(view.has('see-card-transactions')).toBe(false)
  })

  it('leads to all of it when there is more', async () => {
    const api = new CardsApi()
    api.transactions = Array.from({ length: 6 }, (_, at) => transaction(`01jtxnbought0000000000001${at}`, egp(1_000), { account: { id: ids.gold, name: 'Gold card', type: 'credit_card' }, occurred_on: '2026-12-20' }))
    const view = await openPage(page, api)
    expect(view.rows()).toHaveLength(5)
    expect(view.get('see-card-transactions').attributes('href')).toBe(`/en/app/transactions?account=${ids.gold}`)
  })

  it('reads in Arabic with the words for its numbers', async () => {
    const api = new CardsApi()
    const view = await openPage('/app/cards', api)
    expect(text(view, 'card-to-pay')).toContain('بعد 14 يومًا. الحد الأدنى للسداد 150 ج.م')
    expect(text(view, 'card-statements')).toContain('ديسمبر')
    expect(view.wrapper.text()).not.toMatch(/cards\.[a-z]|scheduled\.[a-z]/)
  })

  it.each([
    [{ to_pay: { ...data.gold.to_pay!, due_on: '2026-12-22', days_left: 0 } }, /today\. The least/],
    [{ to_pay: { ...data.gold.to_pay!, due_on: '2026-12-23', days_left: 1, minimum: egp(0) } }, /tomorrow\. The least is paid already/],
    [{ to_pay: { ...data.gold.to_pay!, due_on: '2026-12-20', days_left: -2 }, overdue: egp(300_000) }, /Was to be paid by 20 December.*3,000 ?2 days late\./],
    [{ overdue: egp(25_000) }, /EGP 250 of it is late\./],
    [{ to_pay: null }, /Nothing to pay now ?The next statement comes on 15 January\./],
  ])('says how urgent it is', async (changes, words) => {
    const api = new CardsApi()
    api.cards = [data.card(changes)]
    expect(text(await openPage(page, api), 'card-to-pay')).toMatch(words)
  })

  it('says by how much the limit is passed', async () => {
    const api = new CardsApi()
    api.cards = [data.card({ used: egp(5_100_000), kept: egp(0), available: egp(-100_000) })]
    const view = await openPage(page, api)
    expect(bare(view.wrapper.get('[data-figure="passed"]').text())).toMatch(/Above your limit ?EGP ?1,000/)
  })

  it('has no buttons that would be refused', async () => {
    const view = await openPage(page, viewer())
    for (const testId of ['card-pay', 'card-buy', 'card-settings', 'card-suggestions']) expect(view.has(testId), testId).toBe(false)
    expect(view.has('card-statements')).toBe(true)
  })

  it('has no instalments where nothing repeats: that module is off', async () => {
    const api = new CardsApi(everyKey.filter((key) => !key.startsWith('scheduled.')))
    const view = await openPage(page, api)
    expect(view.has('card-pay')).toBe(true)
    expect(view.has('card-buy')).toBe(false)
    expect(view.has('card-instalments')).toBe(false)
    expect(api.calls('GET', '/scheduled-items')).toHaveLength(0)
  })

  it('is gone when it is no card', async () => {
    const view = await openPage('/en/app/cards/none', new CardsApi())
    expect(view.wrapper.text()).toContain('This card is not here any more')
  })

  it('can be tried again', async () => {
    const api = new CardsApi()
    api.on('GET', '/cards', fail(503, 'server_error'))
    const view = await openPage(page, api)
    expect(view.has('card')).toBe(false)
    api.on('GET', '/cards', { status: 200, body: { data: api.cards } })
    await view.retry()
    expect(view.has('card')).toBe(true)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('can still be seen in the archive, and is not changed there', async () => {
    const api = new CardsApi()
    api.cards = [data.card({ account: { ...data.gold.account, is_archived: true }, can: { update: true, pay: false, buy: false, record_fee: false } })]
    const view = await openPage(page, api)
    expect(view.text('card-archived')).toContain('in the archive')
    for (const testId of ['card-pay', 'card-settings']) expect(view.has(testId), testId).toBe(false)
    await leave(`${page}/settings`)
    await arrive(`${page}/settings`)
    expect(view.has('no-change')).toBe(true)
  })

  it('shows nothing where the module is off, and asks for nothing', async () => {
    const api = new CardsApi(everyKey.filter((key) => !key.startsWith('credit_cards.')))
    const view = await openPage('/en/app/cards', api)
    expect(api.calls('GET', '/cards')).toHaveLength(0)
    expect(view.wrapper.find('nav a[href$="/cards"]').exists()).toBe(false)
  })

  it('shows nothing of one workspace in the next', async () => {
    const api = new CardsApi()
    const view = await openPage('/en/app/cards', api)
    const held = holdAnswers('GET', '/cards')
    await leave(page)
    held.stop()
    api.cards = [data.silver]
    await toShop()
    await held.release()
    expect(view.wrapper.text()).not.toContain('Gold card')
  })
})

describe('the list', () => {
  it('has every card with what is to pay', async () => {
    const view = await openPage('/en/app/cards', new CardsApi().withSilver())
    const rows = view.wrapper.findAll('[data-card-id]').map((row) => bare(row.text()))
    expect(rows[0]).toMatch(/Gold card ?To pay by 5 January ?EGP ?3,000 ?in 14 days/)
    expect(rows[1]).toMatch(/Silver card ?You can still use EGP 49,800 ?EGP ?200 ?Used/)
    await leave(page)
    await arrive(page)
    expect(view.get('back').attributes('href')).toBe('/en/app/cards')
  })

  it('leads to the accounts when there is none, for who may add one', async () => {
    const api = new CardsApi()
    api.cards = []
    const view = await openPage('/en/app/cards', api)
    expect(view.get('empty-state').get('a').attributes('href')).toBe('/en/app/accounts')
  })

  it('has no button for who may not add one', async () => {
    const api = viewer()
    api.cards = []
    const view = await openPage('/en/app/cards', api)
    expect(view.text('empty-state')).toContain('Ask whoever manages the accounts')
    expect(view.get('empty-state').find('a, button').exists()).toBe(false)
  })
})

describe('what the bank agreed on', () => {
  const without = () => {
    const api = new CardsApi()
    api.cards = [data.card(data.bare)]
    return api
  }

  it('is asked first, and the card is there after it', async () => {
    const api = without()
    const view = await openPage('/en/app/cards', api)
    expect(view.has('card-to-pay')).toBe(false)
    expect(text(view, 'card-used')).toContain('3,750.25')
    await view.submit('card-settings-form')
    expect(view.wrapper.findAll('form [aria-invalid="true"]')).toHaveLength(3)
    expect(document.activeElement?.getAttribute('name')).toBe('limit')
    await view.fill({ limit: '50000', statement_day: '١٥', due_day: '5', interest: '3.25' })
    await view.submit('card-settings-form')
    expect(api.calls('PUT', settingsAddress)[0]!.body).toEqual(data.settings({ annual_fee: egp(0), annual_fee_month: null, late_fee: egp(0), cash_advance_fee_percent: '0' }))
    expect(view.has('card-limit')).toBe(true)
    expect(view.toasts()).toContain('up to date')
    expect(document.activeElement).not.toBe(document.body)
  })

  it('is said to who may not add it', async () => {
    const view = await openPage(page, viewer(data.bare))
    expect(view.text('card-no-settings')).toContain('Ask whoever manages it')
    expect(view.has('card-settings-form')).toBe(false)
  })

  it('is sent as a whole, also what was not touched', async () => {
    const api = new CardsApi()
    const view = await openPage(`${page}/settings`, api)
    expect(view.field('annual_month')).toBe('3')
    await view.fill({ limit: '60000', reward: 'cashback' })
    await view.fill({ reward_rate: '1.5' })
    await view.submit('card-settings-form')
    expect(api.calls('PUT', settingsAddress)[0]!.body).toEqual(data.settings({ limit: egp(6_000_000), reward_type: 'cashback', reward_rate: '1.5' }))
    await arrive(page)
  })

  it('asks for the month of a yearly fee, and refuses a percentage the API would', async () => {
    const api = without()
    const view = await openPage(`${page}/settings`, api)
    await view.fill({ limit: '50000', statement_day: '32', due_day: '5', annual_fee: '600', least: '120', interest: '3.25555' })
    await view.submit('card-settings-form')
    const words = view.text('card-settings-form')
    for (const expected of ['Write a day from 1 to 31.', 'Choose a month.', 'above 0 and up to 100', 'at most 4 digits']) expect(words).toContain(expected)
    expect(api.calls('PUT', settingsAddress)).toHaveLength(0)
  })

  it('is saved after all when only the answer was lost', async () => {
    const api = new CardsApi()
    const view = await openPage(`${page}/settings`, api)
    await view.fill({ limit: '60000' })
    const lost = loseAnswers('PUT', settingsAddress)
    await view.submit('card-settings-form')
    lost.stop()
    await arrive(page)
    expect(text(view, 'card-limit')).toContain('EGP 60,000')
  })

  it('says so when it is not known, and keeps what was typed', async () => {
    const api = new CardsApi()
    const view = await openPage(`${page}/settings`, api)
    api.on('PUT', '/accounts/*/card', fail(500, 'server_error'))
    await view.fill({ limit: '60000' })
    await view.submit('card-settings-form')
    expect(view.has('settings-unsure')).toBe(true)
    expect(view.field('limit')).toBe('60000')
    await leave(page)
    await view.click(view.wrapper.get('[data-testid="unsaved"][open] [data-testid="cancel"]').element)
    expect(view.path()).toBe(`${page}/settings`)
  })
})

describe('paying', () => {
  it('opens the transfer with the card and what is to pay', async () => {
    const api = new CardsApi()
    const view = await openPage(page, api)
    expect(view.get('card-pay').attributes('href')).toBe(`${page}/pay`)
    await leave(`${page}/pay`)
    await arrive(`${page}/pay`)
    expect(text(view, 'pay-text')).toContain('EGP 3,000 is to pay by 5 January, and the least is EGP 150')
    expect(view.accountName('to')).toContain('Gold card')
    expect(view.field('amount')).toBe('3000')
    await view.submit('transaction-form')
    expect(api.calls('POST', '/transactions/transfer')[0]!.body).toMatchObject({ from_account_id: accountIds.cash, to_account_id: ids.gold, amount: egp(300_000) })
    await arrive(page)
  })

  it('says that the day is over', async () => {
    const api = new CardsApi()
    api.cards = [data.card({ to_pay: { ...data.gold.to_pay!, due_on: '2026-12-20', days_left: -2 } })]
    expect(text(await openPage(`${page}/pay`, api), 'pay-text')).toBe('EGP 3,000 was to be paid by 20 December. You can pay any amount.')
  })

  it('asks what leaves an account in another currency', async () => {
    const api = new CardsApi()
    api.accounts = api.accounts.filter((account) => [ids.gold, accountIds.dollars].includes(account.id))
    const view = await openPage(`${page}/pay`, api)
    expect(view.field('amount')).toBe('')
    expect(view.field('received')).toBe('3,000')
  })

  it('needs an account to pay from', async () => {
    const api = new CardsApi()
    api.accounts = api.accounts.filter((account) => account.id === ids.gold)
    const view = await openPage(`${page}/pay`, api)
    expect(view.text('no-account')).toContain('no other account')
  })

  it('is not for who may only look', async () => {
    const view = await openPage(`${page}/pay`, viewer())
    expect(view.find('transaction-form').exists()).toBe(false)
  })
})

describe('buying in instalments', () => {
  it('adds them to this card from its next statement on', async () => {
    const api = new CardsApi()
    const view = await openPage(`${page}/instalments`, api)
    expect(view.wrapper.find('[name="kind"], [data-field="account"]').exists()).toBe(false)
    expect(view.field('day')).toBe('2027-01-15')
    await view.fill({ title: 'Fridge', price: '24000', count: '12', fee: '240' })
    await pause()
    expect(bare(view.wrapper.get('[data-payment="1"]').text())).toContain("EGP 2,000 and the bank's fee of EGP 240")
    await view.submit('scheduled-form')
    expect(api.calls('POST', '/scheduled-items')[0]!.body).toMatchObject({ kind: 'card_installment', account_id: ids.gold, title: 'Fridge', amount: egp(200_000), fee: egp(24_000), posting_mode: 'auto', schedule: { starts_on: '2027-01-15', total_occurrences: 12 } })
    await arrive(page)
    expect(text(view, 'card-instalments')).toContain('Fridge')
  })

  it('is not for who may only look', async () => {
    const view = await openPage(`${page}/instalments`, viewer())
    expect(view.find('scheduled-form').exists()).toBe(false)
  })
})

describe('what the bank probably took', () => {
  const withSuggestions = () => {
    const api = new CardsApi()
    api.suggestions = data.suggestions
    return api
  }
  const press = async (view: View, suggestion: string, testId: string) => view.click(view.wrapper.get(`[data-suggestion="${suggestion}"] [data-testid="${testId}"]`).element)
  const interest = `interest-${ids.november}`

  it('is recorded when somebody says so, with the amount of the bank', async () => {
    const api = withSuggestions()
    const view = await openPage(page, api)
    expect(text(view, 'card-suggestions')).toContain('The bank probably took EGP 8.13 interest')
    await press(view, interest, 'suggestion-record')
    await view.fill({ amount: '8.20' })
    await view.submit('fee-form')
    const [sent] = api.calls('POST', `/accounts/${ids.gold}/card/suggestions`)
    expect(sent!.body).toEqual({ kind: 'interest', statement_id: ids.november, amount: egp(820), occurred_on: data.today })
    expect(sent!.headers['idempotency-key']).toBeTruthy()
    expect(isOpen(view)).toBe(false)
    expect(text(view, 'card-suggestions')).not.toContain('interest')
    // The card owes more now.
    expect(api.calls('GET', '/cards').length).toBeGreaterThan(1)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('is not asked again after a no, for the one who said it', async () => {
    const api = withSuggestions()
    const view = await openPage(page, api)
    await press(view, interest, 'suggestion-no')
    expect(text(view, 'card-suggestions')).not.toContain('interest')
    expect(view.toasts()).toContain('Nothing was recorded')
    expect(document.activeElement?.closest('[data-suggestion]')).not.toBeNull()
    await leave('/en/app')
    await arrive('/en/app')
    await leave(page)
    await arrive(page)
    expect(text(view, 'card-suggestions')).toContain('yearly fee')
    expect(text(view, 'card-suggestions')).not.toContain('interest')
    expect(api.calls('POST', `/accounts/${ids.gold}/card/suggestions`)).toHaveLength(0)
  })

  it('goes away when somebody else recorded it', async () => {
    const api = withSuggestions()
    const view = await openPage(page, api)
    api.suggestions = [data.suggestions[1]!]
    await press(view, interest, 'suggestion-record')
    await view.submit('fee-form')
    expect(isOpen(view)).toBe(false)
    expect(view.toasts()).toContain('API message for suggestion_gone')
    expect(text(view, 'card-suggestions')).not.toContain('interest')
  })

  it('is sent with the same key after a lost answer', async () => {
    const api = withSuggestions()
    const view = await openPage(page, api)
    await press(view, 'annual_fee-', 'suggestion-record')
    const lost = loseAnswers('POST', `/accounts/${ids.gold}/card/suggestions`)
    await view.submit('fee-form')
    lost.stop()
    expect(view.text('fee-unsure')).toContain('not recorded twice')
    await view.submit('fee-form')
    const keys = api.calls('POST', `/accounts/${ids.gold}/card/suggestions`).map(({ headers }) => headers['idempotency-key'])
    expect(new Set(keys).size).toBe(1)
    expect(isOpen(view)).toBe(false)
  })

  it('says so when it waits for approval', async () => {
    const api = withSuggestions()
    api.needsApproval = true
    const view = await openPage(page, api)
    await press(view, interest, 'suggestion-record')
    await view.submit('fee-form')
    expect(view.toasts()).toContain('It waits for approval')
  })

  it('is not asked of who may not record it', async () => {
    const api = viewer()
    api.suggestions = data.suggestions
    const view = await openPage(page, api)
    expect(view.has('card-suggestions')).toBe(false)
    expect(api.calls('GET', `/accounts/${ids.gold}/card/suggestions`)).toHaveLength(0)
  })
})

describe('what a card gives back', () => {
  const giving = (kind: 'cashback' | 'points', api = new CardsApi()) => {
    api.cards = api.cards.map((card) => ({ ...card, settings: data.settings({ reward_type: kind, reward_rate: '1' }) }))
    api.rewards = data.rewards
    return api
  }

  it('is a list of notes', async () => {
    const view = await openPage(page, giving('cashback'))
    expect(text(view, 'card-rewards')).toMatch(/EGP 120.50 ?15 Dec · November/)
    expect(text(view, 'card-rewards')).toMatch(/3 points ?1 Jun 2025/)
  })

  it('takes points and money', async () => {
    const api = giving('points')
    const view = await openPage(page, api)
    await view.press('reward-add')
    await view.submit('reward-form')
    expect(view.dialog().text()).toContain('more than zero')
    await view.fill({ value: '١٬٢٥٠', note: 'Trip' })
    await view.submit('reward-form')
    expect(api.calls('POST', `/accounts/${ids.gold}/rewards`)[0]!.body).toEqual({ kind: 'points', value: 1250, earned_on: data.today, note: 'Trip' })
    expect(text(view, 'card-rewards')).toContain('1,250 points')
    expect(document.activeElement).not.toBe(document.body)
  })

  it('says that it may be there after a lost answer, and shows the list as it is', async () => {
    const api = giving('cashback')
    const view = await openPage(page, api)
    await view.press('reward-add')
    await view.fill({ value: '75' })
    const lost = loseAnswers('POST', `/accounts/${ids.gold}/rewards`)
    await view.submit('reward-form')
    lost.stop()
    expect(view.text('unsure')).toContain('may be on the list already')
    expect(text(view, 'card-rewards')).toContain('EGP 75')
    await view.inDialog('cancel')
    await view.click(view.wrapper.get('[data-testid="unsaved"][open] [data-testid="confirm"]').element)
    expect(isOpen(view)).toBe(false)
  })

  it('is not added twice when it is saved again as it is', async () => {
    const api = giving('cashback')
    const before = api.rewards.length
    const view = await openPage(page, api)
    await view.press('reward-add')
    await view.fill({ value: '75' })
    const lost = loseAnswers('POST', `/accounts/${ids.gold}/rewards`)
    await view.submit('reward-form')
    lost.stop()
    await view.submit('reward-form')
    expect(isOpen(view)).toBe(false)
    const keys = api.calls('POST', `/accounts/${ids.gold}/rewards`).map((call) => call.headers['idempotency-key'])
    expect(keys).toHaveLength(2)
    expect(keys[0]).toBe(keys[1])
    expect(api.rewards).toHaveLength(before + 1)
  })

  it('is taken off the list', async () => {
    const api = giving('cashback')
    const view = await openPage(page, api)
    await view.click(view.wrapper.get(`[data-reward-id="${ids.cashback}"] [data-testid="reward-remove"]`).element)
    await view.inDialog('confirm')
    expect(view.wrapper.find(`[data-reward-id="${ids.cashback}"]`).exists()).toBe(false)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('has no buttons for who may only look', async () => {
    const view = await openPage(page, giving('cashback', viewer()))
    expect(view.has('card-rewards')).toBe(true)
    expect(view.has('reward-add')).toBe(false)
    expect(view.has('reward-remove')).toBe(false)
  })
})

describe('the home page', () => {
  const home = async (api: CardsApi) => {
    const own = api.capabilities[shell.ids.personal]!
    api.capabilities[shell.ids.personal] = { ...own, widgets: [{ key: 'card_due', size: 'sm' }] }
    const view = await openPage('/en/app', api)
    await vi.waitFor(() => expect(view.has('card-due')).toBe(true))
    await settle()
    return view
  }
  it('has the cards that are to be paid', async () => {
    const view = await home(new CardsApi().withSilver())
    expect(text(view, 'card-due')).toMatch(/Gold card.*EGP ?3,000 ?in 14 days/)
    expect(text(view, 'card-due')).not.toContain('Silver card')
  })
  it('says when none is', async () => {
    const api = new CardsApi()
    api.cards = [data.silver]
    expect(text(await home(api), 'card-due')).toContain('No card is waiting to be paid.')
  })
})
