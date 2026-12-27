import { beforeEach, describe, expect, it } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import { ids as categoryIds } from '../../categories/tests/fixtures/categories'
import * as data from './fixtures/transactions'
import { TransactionsApi, viewer } from './support/transactions-api'
import { arrive, leave, loseAnswers, onFixtureDay, openPage, type Page } from './support/view'

// The templates, under /app/transactions/templates.
isolateTests()
beforeEach(onFixtureDay)

const { ids } = data
const path = '/en/app/transactions/templates'
const order = (view: Page) => view.wrapper.findAll('[data-template-id]').map((row) => row.attributes('data-template-id'))
const inRow = (view: Page, id: string, testId: string) => view.row(id).get(`[data-testid="${testId}"]`)
const tap = (view: Page, id: string, testId = 'template-use') => view.click(inRow(view, id, testId).element)
const uses = (api: TransactionsApi, id: string) => api.calls('POST', `/templates/${id}/use`)

describe('the list of templates', () => {
  it('has favourites first, and says whose they are', async () => {
    const view = await openPage(path, new TransactionsApi())
    expect(order(view)).toEqual([ids.coffee, ids.monthly, ids.save])
    expect(view.rowText(ids.monthly)).toMatch(/Rent.*Spent · Salary · For everyone here.*6,500/)
    expect(view.rowText(ids.save)).toMatch(/Moved · Salary · to Savings · Only for me.*Asks for the amount/)
  })

  it('loads all of them, page after page', async () => {
    const api = new TransactionsApi()
    api.templates = Array.from({ length: 130 }, (_, at) => data.template(`01jtemp${String(at).padStart(19, '0')}`, `T ${at}`, { type: 'expense' }, { sort: at }))
    const view = await openPage(path, api)
    expect(order(view)).toHaveLength(130)
  })

  it('leads to the first one when there is none', async () => {
    const api = new TransactionsApi()
    api.templates = []
    const view = await openPage(path, api)
    expect(view.wrapper.text()).toContain('record it with one tap')
    expect(view.wrapper.findAll(`a[href="${path}/new"]`)).toHaveLength(2)
  })

  it('lets a viewer look only', async () => {
    const view = await openPage(path, viewer())
    expect(order(view)).toEqual([ids.monthly])
    for (const part of ['template-use', 'template-edit', 'template-delete', 'template-favourite', 'add-template']) expect(view.has(part)).toBe(false)
  })

  it('says when it did not load', async () => {
    const api = new TransactionsApi().on('GET', '/templates', fail(500, 'server_error'))
    const view = await openPage(path, api)
    api.on('GET', '/templates', { status: 200, body: { data: data.templates, meta: { next_cursor: null } } })
    await view.retry()
    expect(order(view)).toHaveLength(3)
  })

  it('moves a favourite to the front, and the focus with it', async () => {
    const api = new TransactionsApi()
    const view = await openPage(path, api)
    await tap(view, ids.monthly, 'template-favourite')
    expect(api.calls('PATCH', `/templates/${ids.monthly}`)[0]!.body).toEqual({ is_favorite: true })
    expect(order(view)).toEqual([ids.monthly, ids.coffee, ids.save])
    expect(document.activeElement).toBe(inRow(view, ids.monthly, 'template-favourite').element)
  })

  it('has the newest list after a change that got no answer', async () => {
    const view = await openPage(path, new TransactionsApi())
    const lost = loseAnswers('PATCH', `/templates/${ids.monthly}`)
    await tap(view, ids.monthly, 'template-favourite')
    lost.stop()
    expect(inRow(view, ids.monthly, 'template-favourite').attributes('aria-pressed')).toBe('true')
  })

  it('deletes one after asking, and goes on with the next', async () => {
    const api = new TransactionsApi()
    const view = await openPage(path, api)
    await tap(view, ids.coffee, 'template-delete')
    expect(view.dialog().text()).toContain('Coffee')
    await view.inDialog('confirm')
    expect(order(view)).toEqual([ids.monthly, ids.save])
    expect(view.row(ids.monthly).element.contains(document.activeElement)).toBe(true)
  })
})

describe('using one', () => {
  it('records it with one tap, and once with two', async () => {
    const api = new TransactionsApi()
    const view = await openPage(path, api)
    const before = api.calls('GET', '/accounts').length
    void inRow(view, ids.coffee, 'template-use').trigger('click')
    void inRow(view, ids.coffee, 'template-use').trigger('click')
    await settle()
    // Just after the answer as well.
    await tap(view, ids.coffee)
    expect(uses(api, ids.coffee)).toHaveLength(1)
    expect(inRow(view, ids.coffee, 'template-use').text()).toBe('Recorded')
    expect(view.toasts()).toContain('Recorded.')
    expect(api.transactions[1]).toMatchObject({ source: 'template', amount: data.egp(4_500) })
    expect(api.calls('GET', '/accounts').length).toBeGreaterThan(before)
  })

  it('asks for the amount first when it has none', async () => {
    const api = new TransactionsApi()
    const view = await openPage(path, api)
    await tap(view, ids.save)
    expect(view.dialog().text()).toContain('How much is it this time?')
    await view.dialog().get('form').trigger('submit')
    await settle()
    expect(view.dialog().text()).toContain('Write the amount.')
    await view.dialog().get('input').setValue('300')
    await view.dialog().get('form').trigger('submit')
    await settle()
    expect(uses(api, ids.save).map((call) => call.body)).toEqual([{ amount: data.egp(30_000) }])
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
  })

  it('opens the form when more than the amount is missing', async () => {
    const api = new TransactionsApi()
    api.templates = [data.template(ids.coffee, 'Coffee', { type: 'expense', lines: [{ category_id: categoryIds.eatingOut }], tag_ids: [categoryIds.work], amount: data.egp(4_500) })]
    const view = await openPage(path, api)
    await tap(view, ids.coffee)
    await arrive(`/en/app/transactions/new?template=${ids.coffee}`)
    expect(view.text('page-title')).toBe('Coffee')
    expect(view.wrapper.findAll('input[type="radio"]')).toHaveLength(0)
    await view.submit('transaction-form')
    expect(uses(api, ids.coffee)[0]!.body).toMatchObject({ account_id: accountIds.cash, amount: data.egp(4_500), lines: [{ category_id: categoryIds.eatingOut }], tag_ids: [categoryIds.work] })
    expect(uses(api, ids.coffee)[0]!.body).not.toHaveProperty('type')
  })

  it('leads to the form when something it names is gone', async () => {
    const api = new TransactionsApi().on('POST', '/templates/*/use', fail(422, 'validation_failed', { fields: { account_id: ['This account is archived.'] } }))
    const view = await openPage(path, api)
    await tap(view, ids.coffee)
    expect(view.text('template-refused')).toContain('This account is archived.')
    expect(view.get('template-in-form').attributes('href')).toBe(`/en/app/transactions/new?template=${ids.coffee}`)
  })

  it('sends the same again after a lost answer, which records it once', async () => {
    const api = new TransactionsApi()
    const view = await openPage(path, api)
    const lost = loseAnswers('POST', `/templates/${ids.coffee}/use`)
    await tap(view, ids.coffee)
    expect(view.row(ids.coffee).get('[data-testid="unsure"]').text()).toContain('it may be recorded')
    lost.stop()
    // Another one meanwhile does not take its key.
    await tap(view, ids.monthly)
    await tap(view, ids.coffee)
    const keys = uses(api, ids.coffee).map((call) => call.headers['idempotency-key'])
    expect(keys[1]).toBe(keys[0])
    expect(api.transactions.filter((item) => item.amount.amount === 4_500)).toHaveLength(1)
  })
})

describe('the form of a template', () => {
  const save = (view: Page) => view.submit('template-form')

  it('takes a name and leaves the rest open', async () => {
    const api = new TransactionsApi()
    const view = await openPage(`${path}/new`, api)
    await save(view)
    expect(view.wrapper.text()).toContain('Give it a name.')
    await view.fill({ name: 'Taxi' })
    await save(view)
    await arrive(path)
    expect(api.calls('POST', '/templates')[0]!.body).toEqual({ name: 'Taxi', is_shared: false, is_favorite: false, payload: { type: 'expense' } })
  })

  it('starts with a transaction', async () => {
    const api = new TransactionsApi()
    const view = await openPage(`${path}/new?from=${ids.market}`, api)
    expect(view.field('name')).toBe('Big market')
    await view.click(view.wrapper.get('[data-shared="true"]').element)
    await save(view)
    expect(api.calls('POST', '/templates')[0]!.body).toEqual({
      name: 'Big market',
      is_shared: true,
      is_favorite: false,
      payload: {
        type: 'expense',
        account_id: accountIds.cash,
        amount: data.egp(80_000),
        description: 'Big market',
        lines: [
          { category_id: categoryIds.groceries, amount: data.egp(60_000) },
          { category_id: categoryIds.home, amount: data.egp(20_000), note: 'Two lamps' },
        ],
      },
    })
  })

  it('does not share a private account', async () => {
    const api = new TransactionsApi()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ name: 'Saving' })
    await view.account('account', 'Savings')
    await view.click(view.wrapper.get('[data-shared="true"]').element)
    expect(view.text('shared-problem')).toContain('a private account that only you see')
    await save(view)
    expect(api.calls('POST', '/templates')).toHaveLength(0)
  })

  it('changes only what was changed', async () => {
    const api = new TransactionsApi()
    const view = await openPage(`${path}/${ids.monthly}`, api)
    await view.fill({ name: 'Flat' })
    await save(view)
    await arrive(path)
    expect(api.calls('PATCH', `/templates/${ids.monthly}`)[0]!.body).toEqual({ name: 'Flat' })
  })

  it('sends the whole payload when something of it changed', async () => {
    const api = new TransactionsApi()
    const view = await openPage(`${path}/${ids.monthly}`, api)
    await view.fill({ amount: '7000' })
    await save(view)
    expect(api.calls('PATCH', `/templates/${ids.monthly}`)[0]!.body).toEqual({ payload: { ...data.templates[0]!.payload, amount: data.egp(700_000) } })
  })

  it('says that a new one may be saved when no answer comes', async () => {
    const view = await openPage(`${path}/new`, new TransactionsApi())
    await view.fill({ name: 'Taxi' })
    const lost = loseAnswers('POST', '/templates')
    await save(view)
    lost.stop()
    expect(view.text('template-unsure')).toContain('Look in the list before you save it again.')
  })

  it('takes a change that was saved after all for saved', async () => {
    const api = new TransactionsApi()
    const view = await openPage(`${path}/${ids.monthly}`, api)
    await view.fill({ name: 'Flat', amount: '7000' })
    const lost = loseAnswers('PATCH', `/templates/${ids.monthly}`)
    await save(view)
    lost.stop()
    await arrive(path)
    expect(api.calls('PATCH', `/templates/${ids.monthly}`)).toHaveLength(1)
  })

  it('puts a refusal next to its field', async () => {
    const api = new TransactionsApi().on('POST', '/templates', fail(422, 'validation_failed', { fields: { 'payload.account_id': ['Not yours.'], name: ['Too long.'] } }))
    const view = await openPage(`${path}/new`, api)
    await view.fill({ name: 'Taxi' })
    await save(view)
    expect(view.wrapper.text()).toContain('Not yours.')
    expect(view.wrapper.text()).toContain('Too long.')
    expect(view.has('form-error')).toBe(false)
  })

  it('asks before what is typed goes away', async () => {
    const view = await openPage(`${path}/new`, new TransactionsApi())
    await view.fill({ name: 'Taxi' })
    await leave(path)
    expect(view.get('unsaved').attributes('open')).toBeDefined()
  })

  it('is not there for what may not be changed, or who may not make one', async () => {
    const view = await openPage(`${path}/${ids.monthly}`, viewer())
    expect(view.has('no-change')).toBe(true)
    await leave(`${path}/new`)
    await arrive(`${path}/new`)
    expect(view.has('no-access')).toBe(true)
  })
})
