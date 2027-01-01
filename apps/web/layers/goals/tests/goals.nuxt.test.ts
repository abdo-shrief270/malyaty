import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests } from '../../../tests/support/nuxt'
import { arrive, holdAnswers, leave, loseAnswers, onFixtureDay, openPage, toShop, type Page } from '../../transactions/tests/support/view'
import { wordsOf } from '../../budgets/tests/support/words'
import * as data from './fixtures/goals'
import { everyKey, goalViewer, GoalsApi } from './support/goals-api'

// Goals: the list, one of them with what was put in, the form, money put aside and taken back, and the widget of the home page.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids, egp } = data
const LIST = '/en/app/goals'
const ONE = `${LIST}/${ids.aswan}`
const PUT_IN = `/goals/${ids.aswan}/contributions`
const textOf = (view: Page, testId: string) => wordsOf(view.get(testId))
const card = (view: Page, id: string) => view.wrapper.get(`[data-goal-id="${id}"]`)
const shownIds = (view: Page) => view.wrapper.findAll('[data-goal-id]').map((item) => item.attributes('data-goal-id'))
const rows = (view: Page) => view.wrapper.findAll('[data-contribution-id]').map((item) => wordsOf(item))
const isOpen = (view: Page) => view.wrapper.find('dialog[open]').exists()

describe('the list', () => {
  it('has each goal with what it takes', async () => {
    const view = await openPage(LIST, new GoalsApi())
    expect(shownIds(view)).toEqual([ids.aswan, ids.laptop, ids.hard])
    expect(wordsOf(card(view, ids.aswan))).toBe('Trip to Aswan by 31 May 2027 EGP 15,000 of EGP 24,000 EGP 1,500 a month gets you there Put money aside')
    expect(wordsOf(card(view, ids.hard))).toBe('For hard days no date EGP 60,000 of EGP 60,000 You did it')
  })

  it('says it otherwise without a day, in the last month, and after the day', async () => {
    const api = new GoalsApi()
    const [goal] = data.goals
    api.goals = [data.goalOf({ ...goal!, target_on: null }), data.goalOf({ ...goal!, id: ids.laptop, target_on: '2026-12-31' }), data.goalOf({ ...goal!, id: ids.hard, target_on: '2026-12-01' })]
    const view = await openPage(LIST, api)
    expect(view.wrapper.findAll('[data-testid="goal-hint"]').map((hint) => wordsOf(hint))).toEqual(['EGP 9,000 to go', 'EGP 9,000 this month gets you there', 'The day has passed, with EGP 9,000 to go'])
  })

  it('reads in Arabic', async () => {
    const view = await openPage('/app/goals', new GoalsApi())
    expect(wordsOf(card(view, ids.aswan))).toMatch(/قبل 31 مايو 2027.*من 24,000 ج\.م 1,500 ج\.م شهريًا تكفي للوصول ضع مبلغًا جانبًا/)
    expect(wordsOf(card(view, ids.hard))).toMatch(/بدون تاريخ.*وصلت إلى هدفك/)
  })

  it('has the archived ones behind their own address', async () => {
    const view = await openPage(`${LIST}?show=archived`, new GoalsApi())
    expect(shownIds(view)).toEqual([ids.old])
    expect(view.has('put-aside')).toBe(false)
  })

  it('leads to the first one, and a viewer nowhere', async () => {
    const api = new GoalsApi()
    api.goals = []
    const view = await openPage(LIST, api)
    expect(view.get('empty-state').get('a').attributes('href')).toBe(`${LIST}/new`)
  })

  it('has nothing to press for a viewer', async () => {
    const view = await openPage(LIST, goalViewer())
    expect([view.has('add-goal'), view.has('put-aside'), shownIds(view).length]).toEqual([false, false, 3])
  })

  it('is not for who may not see it', async () => {
    const view = await openPage(LIST, new GoalsApi(['transactions.view']))
    expect(view.has('no-access')).toBe(true)
  })

  it('can be tried again', async () => {
    const api = new GoalsApi()
    api.on('GET', '/goals', () => fail(500, 'server_error'))
    const view = await openPage(LIST, api)
    api.on('GET', '/goals', () => ({ status: 200, body: { data: data.goals, meta: { next_cursor: null } } }))
    await view.retry()
    expect(shownIds(view)).toHaveLength(4)
  })

  it('shows nothing of one workspace in the next', async () => {
    const api = new GoalsApi()
    const view = await openPage(LIST, api)
    api.goals = []
    await toShop()
    expect(view.wrapper.text()).not.toContain('Aswan')
  })
})

describe('money is put aside', () => {
  it('from the list, and the goal follows at once', async () => {
    const api = new GoalsApi()
    const view = await openPage(LIST, api)
    await view.click(card(view, ids.aswan).get('[data-testid="put-aside"]').element)
    expect(wordsOf(view.dialog())).toContain('It moves no money between accounts')
    expect(view.field('day')).toBe(data.today)
    await view.fill({ amount: '٢٠٠٠', note: ' Bonus ' })
    await view.submit('contribution-form')
    const [sent] = api.calls('POST', PUT_IN)
    expect(sent!.body).toEqual({ amount: egp(200_000), contributed_on: data.today, note: 'Bonus', transaction_id: null })
    expect(sent!.headers['idempotency-key']).toBeTruthy()
    expect(wordsOf(card(view, ids.aswan))).toContain('EGP 17,000')
    expect(view.toasts()).toContain('added to')
    expect(document.activeElement).toBe(card(view, ids.aswan).get('[data-testid="put-aside"]').element)
  })

  it('wants an amount and a day that is not to come', async () => {
    const api = new GoalsApi()
    const view = await openPage(ONE, api)
    await view.press('put-aside')
    await view.fill({ amount: '0', day: '2027-01-01' })
    await view.submit('contribution-form')
    expect(wordsOf(view.dialog())).toMatch(/more than zero.*cannot be after today/)
    expect(api.calls('POST', PUT_IN)).toHaveLength(0)
  })

  it('is noted once when the answer got lost', async () => {
    const api = new GoalsApi()
    const view = await openPage(ONE, api)
    await view.press('put-aside')
    await view.fill({ amount: '2000' })
    const lost = loseAnswers('POST', PUT_IN)
    await view.submit('contribution-form')
    expect(textOf(view, 'unsure')).toContain('Saving again as it is does not note it twice.')
    // What is behind the dialog is as the API has it now.
    expect(textOf(view, 'goal-hero')).toContain('17,000')
    lost.stop()
    await view.submit('contribution-form')
    expect(isOpen(view)).toBe(false)
    expect(api.contributions[ids.aswan]).toHaveLength(5)
  })

  it('names the transaction, which says how much and when', async () => {
    const api = new GoalsApi()
    const view = await openPage(ONE, api)
    await view.press('put-aside')
    await view.pick(view.get('transaction-picker').element, 'Fonts', true)
    const asked = Object.fromEntries(api.calls('GET', '/transactions').at(-1)!.query)
    expect(asked).toMatchObject({ 'filter[status]': 'posted', 'filter[visibility]': 'workspace', 'filter[amount][currency]': 'EGP', 'filter[search]': 'Fonts' })
    expect(view.field('day')).toBe('2026-12-04')
    await view.submit('contribution-form')
    expect(api.calls('POST', PUT_IN)[0]!.body).toMatchObject({ amount: egp(60_000), contributed_on: '2026-12-04', transaction_id: '01jprj00000000000000000061' })
    expect(view.wrapper.get('[data-testid="contribution-transaction"]').attributes('href')).toBe('/en/app/transactions/01jprj00000000000000000061')
  })

  it('takes no more than the transaction has', async () => {
    const view = await openPage(ONE, new GoalsApi())
    await view.press('put-aside')
    await view.pick(view.get('transaction-picker').element, 'Fonts', true)
    await view.fill({ amount: '601' })
    await view.submit('contribution-form')
    expect(wordsOf(view.dialog())).toContain('more than the amount of the transaction, EGP 600')
  })

  it('opens from the quick action, and asks for which goal', async () => {
    const api = new GoalsApi()
    const view = await openPage(`${LIST}?put=1`, api)
    expect(isOpen(view)).toBe(true)
    expect(view.path()).toBe(LIST)
    await view.fill({ amount: '100' })
    await view.submit('contribution-form')
    expect(wordsOf(view.dialog())).toContain('Choose a goal.')
    await view.fill({ goal: ids.laptop })
    await view.submit('contribution-form')
    expect(api.calls('POST', `/goals/${ids.laptop}/contributions`)).toHaveLength(1)
  })

  it('asks before what was typed goes away', async () => {
    const view = await openPage(ONE, new GoalsApi())
    await view.press('put-aside')
    await view.fill({ amount: '100' })
    await leave(LIST)
    expect(view.path()).toBe(ONE)
  })

  it('says that the goal is archived now', async () => {
    const api = new GoalsApi()
    const view = await openPage(ONE, api)
    await view.press('put-aside')
    await view.fill({ amount: '100' })
    api.goals = api.goals.map((goal) => (goal.id === ids.aswan ? data.goalOf({ ...goal, status: 'archived', can: { ...goal.can, contribute: false } }) : goal))
    await view.submit('contribution-form')
    expect(textOf(view, 'form-error')).toBe('This goal is archived. Bring it back first.')
    expect(view.field('amount')).toBe('100')
  })
})

describe('one goal', () => {
  it('has what is saved, what it takes, and what was put in', async () => {
    const view = await openPage(ONE, new GoalsApi())
    expect(textOf(view, 'goal-hero')).toBe('You have saved EGP 15,000 of EGP 24,000, by 31 May 2027')
    expect(textOf(view, 'goal-tiles')).toBe(`Still to save EGP 9,000 Each month EGP 1,500 Kept in ${data.accountName}`)
    expect(rows(view)).toEqual([
      'December 5 Dec 2026, by Omar EGP +2,000',
      'November 28 Nov 2026, by Mona EGP +1,500',
      'Eid gift 2 Nov 2026, by Omar EGP +3,500',
      'Start 1 Oct 2026, by Omar EGP +8,000',
    ])
  })

  it('takes one back after a question, and the goal follows', async () => {
    const api = new GoalsApi()
    const view = await openPage(ONE, api)
    await view.click(view.wrapper.get(`[data-contribution-id="${ids.eid}"] [data-testid="take-back"]`).element)
    expect(wordsOf(view.dialog())).toContain('EGP 3,500 leaves the goal')
    await view.inDialog('confirm')
    expect(rows(view)).toHaveLength(3)
    expect(textOf(view, 'goal-hero')).toContain('11,500')
    expect(document.activeElement).toBe(view.wrapper.get(`[data-contribution-id="${ids.start}"] button`).element)
  })

  it('sees that one was taken back though no answer came', async () => {
    const api = new GoalsApi()
    const view = await openPage(ONE, api)
    loseAnswers('DELETE', `${PUT_IN}/${ids.eid}`)
    await view.click(view.wrapper.get(`[data-contribution-id="${ids.eid}"] [data-testid="take-back"]`).element)
    await view.inDialog('confirm')
    expect(isOpen(view)).toBe(false)
    expect(rows(view)).toHaveLength(3)
  })

  it('says which does not count', async () => {
    const api = new GoalsApi()
    api.contributions = { [ids.aswan]: [{ ...data.contributions[0]!, counts: false }] }
    const view = await openPage(ONE, api)
    expect(textOf(view, 'not-counted')).toContain('the transaction was cancelled')
  })

  it('comes back from the archive', async () => {
    const api = new GoalsApi()
    const view = await openPage(`${LIST}/${ids.old}`, api)
    expect(view.has('put-aside')).toBe(false)
    await view.press('goal-restore')
    expect(api.calls('PATCH', `/goals/${ids.old}`)[0]!.body).toEqual({ is_archived: false })
    expect([view.has('goal-archived'), view.has('put-aside')]).toEqual([false, true])
    expect(document.activeElement).toBe(view.get('put-aside').element)
  })

  it('says that it is gone', async () => {
    const view = await openPage(`${LIST}/01jgoa00000000000000000099`, new GoalsApi())
    expect(view.wrapper.text()).toContain('This goal is not there any more.')
  })

  it('is only to look at for a viewer', async () => {
    const view = await openPage(ONE, goalViewer())
    expect([view.has('put-aside'), view.has('goal-edit'), view.has('take-back')]).toEqual([false, false, false])
    expect(rows(view)).toHaveLength(4)
  })

  it('does not lead anybody of another workspace anywhere', async () => {
    const view = await openPage(ONE, new GoalsApi())
    await view.press('put-aside')
    await view.fill({ amount: '100' })
    const held = holdAnswers('POST', PUT_IN)
    void view.submit('contribution-form')
    await vi.waitFor(() => expect(held.waiting()).toBe(1))
    await toShop()
    await held.release()
    expect(view.toasts()).not.toContain('added to')
  })
})

describe('the form', () => {
  it('starts a goal', async () => {
    const api = new GoalsApi()
    const view = await openPage(`${LIST}/new`, api)
    await view.submit('goal-form')
    expect(view.wrapper.text()).toContain('Write a name for the goal.')
    expect(view.wrapper.text()).toContain('Write the amount.')
    await view.fill({ name: ' Bike ', amount: '٥٠٠٠', day: '2026-12-01' })
    await view.submit('goal-form')
    expect(view.wrapper.text()).toContain('Choose today or a later day.')
    await view.fill({ day: '2027-06-01' })
    await view.submit('goal-form')
    await arrive(/\/en\/app\/goals\/01jnew/)
    expect(api.calls('POST', '/goals')[0]!.body).toEqual({ name: 'Bike', target: egp(500_000), target_on: '2027-06-01', account_id: null })
    expect(textOf(view, 'page-title')).toBe('Bike')
  })

  it('refuses a private account before the API does', async () => {
    const api = new GoalsApi()
    const own = api.accounts.find((account) => account.visibility === 'private')!
    const view = await openPage(`${LIST}/new`, api)
    await view.pick(view.get('account-picker').element, own.name)
    expect(view.wrapper.text()).toContain('This account is private')
    await view.fill({ name: 'Bike', amount: '5000' })
    await view.submit('goal-form')
    expect(api.calls('POST', '/goals')).toHaveLength(0)
  })

  it('says that a new one may be there when no answer came', async () => {
    const api = new GoalsApi()
    const view = await openPage(`${LIST}/new`, api)
    await view.fill({ name: 'Bike', amount: '5000' })
    loseAnswers('POST', '/goals')
    await view.submit('goal-form')
    expect(textOf(view, 'goal-unsure')).toContain('may have been added')
    expect(view.field('name')).toBe('Bike')
  })

  it('sends only what changed, so that a hidden account stays', async () => {
    const api = new GoalsApi()
    api.goals = api.goals.map((goal) => ({ ...goal, account: null }))
    const view = await openPage(`${ONE}/edit`, api)
    await view.fill({ amount: '30000' })
    await view.submit('goal-form')
    await arrive(ONE)
    expect(api.calls('PATCH', `/goals/${ids.aswan}`)[0]!.body).toEqual({ target: egp(3_000_000) })
  })

  it('takes a day that has passed when it was there', async () => {
    const api = new GoalsApi()
    api.goals = [data.goalOf({ ...data.goals[0]!, target_on: '2026-12-01' })]
    const view = await openPage(`${ONE}/edit`, api)
    await view.fill({ name: 'Aswan' })
    await view.submit('goal-form')
    await arrive(ONE)
    expect(api.goals[0]!.name).toBe('Aswan')
  })

  it('archives after a question', async () => {
    const api = new GoalsApi()
    const view = await openPage(`${ONE}/edit`, api)
    await view.press('goal-archive')
    await view.inDialog('confirm')
    await arrive(LIST)
    expect(api.goals.find((goal) => goal.id === ids.aswan)!.status).toBe('archived')
    expect(shownIds(view)).toEqual([ids.laptop, ids.hard])
  })

  it('deletes also when the answer got lost', async () => {
    const api = new GoalsApi()
    const view = await openPage(`${ONE}/edit`, api)
    loseAnswers('DELETE', `/goals/${ids.aswan}`)
    await view.press('goal-delete')
    expect(wordsOf(view.dialog())).toContain('cannot be undone')
    await view.inDialog('confirm')
    await arrive(LIST)
    expect(view.toasts()).toContain('The goal was deleted.')
  })

  it('is not for a viewer', async () => {
    const view = await openPage(`${ONE}/edit`, goalViewer())
    expect([view.has('no-change'), view.has('goal-form'), view.has('goal-delete')]).toEqual([true, false, false])
  })
})

describe('the home page', () => {
  it('has the goals whose day comes first', async () => {
    const view = await openPage('/en/app', new GoalsApi())
    expect(textOf(view, 'goals-widget')).toMatch(/Trip to Aswan EGP 15,000 of EGP 24,000 EGP 1,500 a month gets you there New laptop/)
    expect(view.get('see-goals').attributes('href')).toBe(LIST)
  })

  const reach = (api: GoalsApi) => {
    api.goals = api.goals.slice(0, 1).map((goal) => data.goalOf({ ...goal, saved: goal.target, status: 'reached' }))
    return api
  }

  it('says that every goal is reached, and still leads to them', async () => {
    const view = await openPage('/en/app', reach(new GoalsApi()))
    expect(textOf(view, 'goals-widget')).toContain('You reached every goal. What do you want to save for next? New goal')
    expect(view.get('see-goals').attributes('href')).toBe(LIST)
  })

  it('says it to a viewer without asking for another one', async () => {
    const view = await openPage('/en/app', reach(goalViewer()))
    expect(textOf(view, 'goals-widget')).toMatch(/Every goal is reached\.$/)
    expect(view.has('see-goals')).toBe(true)
  })

  it('asks for a first one when there is none', async () => {
    const api = new GoalsApi()
    api.goals = []
    const view = await openPage('/en/app', api)
    expect(textOf(view, 'goals-widget')).toContain('Say what you want to save for.')
    expect(view.has('see-goals')).toBe(false)
  })

  it('has the quick action where the API sends it', async () => {
    const view = await openPage('/en/app', new GoalsApi())
    expect(view.wrapper.findAll('a').some((link) => link.attributes('href') === `${LIST}?put=1`)).toBe(true)
  })

  it('has none for who may not put money aside', async () => {
    const view = await openPage('/en/app', new GoalsApi(everyKey.filter((key) => !['goals.create', 'goals.manage'].includes(key))))
    expect(view.wrapper.findAll('a').some((link) => link.attributes('href') === `${LIST}?put=1`)).toBe(false)
  })
})
