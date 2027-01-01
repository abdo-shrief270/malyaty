import { beforeEach, describe, expect, it } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import { ids as categoryIds } from '../../categories/tests/fixtures/categories'
import { payment } from '../../contacts/tests/fixtures/contacts'
import { egp, ids } from '../../people_ledger/tests/fixtures/people'
import { viewer as peopleViewer } from '../../people_ledger/tests/support/people-api'
import { wordsOf } from '../../people_ledger/tests/support/words'
import { ids as transactionIds } from '../../transactions/tests/fixtures/transactions'
import { arrive, leave, loseAnswers, onFixtureDay, openPage as open } from '../../transactions/tests/support/view'
import { everyKey, SplitsApi } from './support/splits-api'

// Costs that several people share, under /app/shared-expenses.
isolateTests()
beforeEach(onFixtureDay)

const path = '/en/app/shared-expenses'
async function openPage(where: string, api: SplitsApi) {
  const view = await open(where, api)
  const share = (who: string) => view.wrapper.get(`[data-contact="${who}"]`)
  return {
    ...view,
    text: (testId: string) => wordsOf(view.get(testId).element),
    share: (who: string) => wordsOf(share(who).element),
    shares: () => view.wrapper.findAll('[data-contact]').map((row) => row.attributes('data-contact')),
    part: async (who: string, value: string) => {
      await share(who).get('input').setValue(value)
      await settle()
    },
    takeOut: (who: string) => view.click(share(who).get('[data-testid="take-out"]').element),
    add: async (name: string) => {
      await view.press('add-person')
      await view.pick(view.get('contact-picker').element, name, true)
    },
    method: (name: string) => view.click(view.wrapper.get(`[data-method="${name}"]`).element),
    figure: (key: string) => wordsOf(view.wrapper.get(`[data-figure="${key}"] dd`).element),
  }
}
/** Something is paid of the part of Sara. */
const withPaid = () => {
  const api = new SplitsApi()
  api.contactsApi.pay(api.due(ids.saraPart), [payment('01jpay00000000000000000009', egp(10_000))])
  return api
}

describe('a new cost', () => {
  const filled = async (api = new SplitsApi()) => {
    const view = await openPage(`${path}/new`, api)
    await view.fill({ title: 'Dinner by the Nile', amount: '1,350' })
    await view.add('Sara')
    await view.add('Youssef')
    return { api, view }
  }

  it('is split equally, shows what each pays, and says what comes back', async () => {
    const { api, view } = await filled()
    expect(view.shares()).toEqual(['me', ids.sara, ids.youssef])
    expect(view.share('me')).toBe('Y You your own part EGP 450')
    expect(view.share(ids.sara)).toBe('S Sara will owe you EGP 450')
    expect([view.figure('paid'), view.figure('own'), view.figure('back')]).toEqual(['EGP 1,350', 'EGP 450', 'EGP 900'])
    expect(view.text('split-save')).toBe('Split EGP 1,350')
    await view.submit('split-form')
    const [call] = api.calls('POST', '/shared-expenses')
    expect(call!.body).toEqual({ title: 'Dinner by the Nile', split_method: 'equal', shares: [{ contact_id: null }, { contact_id: ids.sara }, { contact_id: ids.youssef }], account_id: accountIds.cash, occurred_on: '2026-12-22', amount: egp(135_000) })
    expect(call!.headers['idempotency-key']).toBeTruthy()
    await arrive(new RegExp(`^${path}/01jspl`))
    expect(view.text('page-title')).toBe('Dinner by the Nile')
    expect(view.wrapper.findAll('[data-share]')).toHaveLength(3)
  })

  it('gives what does not divide to the first ones', async () => {
    const { view } = await filled()
    await view.fill({ amount: '10' })
    expect([view.share('me'), view.share(ids.sara), view.share(ids.youssef)].map((text) => text.match(/EGP .*/)![0])).toEqual(['EGP 3.34', 'EGP 3.33', 'EGP 3.33'])
  })

  it('is split by amount: the own part is what the others leave', async () => {
    const { api, view } = await filled()
    await view.method('exact')
    // It starts with what stood there.
    expect((view.wrapper.get(`[data-contact="${ids.sara}"] input`).element as HTMLInputElement).value).toBe('450')
    await view.part(ids.sara, '1,000')
    expect(view.text('shares-error')).toBe('These parts are more than what you paid.')
    await view.submit('split-form')
    expect(api.calls('POST', '/shared-expenses')).toHaveLength(0)
    await view.part(ids.sara, '500.50')
    expect(view.figure('own')).toBe('EGP 399.50')
    await view.submit('split-form')
    expect(api.calls('POST', '/shared-expenses')[0]!.body).toMatchObject({ split_method: 'exact', shares: [{ contact_id: null, amount: egp(39_950) }, { contact_id: ids.sara, amount: egp(50_050) }, { contact_id: ids.youssef, amount: egp(45_000) }] })
  })

  it('is split by percent, in the numbers of either language', async () => {
    const { api, view } = await filled()
    await view.method('percent')
    await view.part(ids.sara, '٣٣٫٣٣')
    await view.part(ids.youssef, '66.67')
    expect(view.figure('own')).toBe('EGP 0')
    await view.submit('split-form')
    expect(api.calls('POST', '/shared-expenses')[0]!.body).toMatchObject({ split_method: 'percent', shares: [{ contact_id: null, percent: '0' }, { contact_id: ids.sara, percent: '33.33' }, { contact_id: ids.youssef, percent: '66.67' }] })
  })

  it('says what is wrong with a part', async () => {
    const { view } = await filled()
    await view.method('percent')
    await view.part(ids.sara, '12.345')
    await view.part(ids.youssef, '')
    await view.submit('split-form')
    expect(view.share(ids.sara)).toContain('Write a percentage up to 100')
    expect(view.share(ids.youssef)).toContain('Write their part.')
    await view.part(ids.sara, '80')
    await view.part(ids.youssef, '30')
    expect(view.text('shares-error')).toBe('These parts are more than 100 percent.')
  })

  it('has each person once, and keeps the focus when one is taken out', async () => {
    const { view } = await filled()
    await view.add('Sara')
    expect(view.wrapper.text()).toContain('is in the list already')
    expect(view.shares()).toHaveLength(3)
    await view.takeOut(ids.sara)
    expect(view.shares()).toEqual(['me', ids.youssef])
    expect(document.activeElement).toBe(view.get('contact-picker').element)
  })

  it('needs a title, an amount and somebody', async () => {
    const api = new SplitsApi()
    const view = await openPage(`${path}/new`, api)
    await view.submit('split-form')
    expect(view.wrapper.text()).toContain('Write what it was.')
    expect(view.text('shares-error')).toBe('Add at least one person to share with.')
    expect(document.activeElement).toBe(view.wrapper.get('[name="title"]').element)
    expect(api.calls('POST', '/shared-expenses')).toHaveLength(0)
  })

  it('puts what the API says about one part beside it', async () => {
    const { api, view } = await filled()
    api.on('POST', '/shared-expenses', fail(422, 'validation_failed', { fields: { 'shares.1.contact_id': ['This contact is archived.'] } }))
    await view.submit('split-form')
    expect(view.share(ids.sara)).toContain('This contact is archived.')
    expect(view.has('form-error')).toBe(false)
  })

  it('says that it may be saved when no answer comes, and does not do it twice', async () => {
    const { api, view } = await filled()
    const lost = loseAnswers('POST', '/shared-expenses')
    await view.submit('split-form')
    lost.stop()
    expect(view.text('unsure')).toContain('it may be saved')
    expect(view.get('look-in-list').attributes('href')).toBe(path)
    await view.submit('split-form')
    await arrive(new RegExp(`^${path}/01jspl`))
    expect(api.splits).toHaveLength(2)
  })

  it('says why it is refused', async () => {
    const { api, view } = await filled()
    api.needsApproval = true
    await view.submit('split-form')
    expect(view.text('form-error')).toContain('wants an approval for this amount first')
  })

  it('asks before what is typed is lost', async () => {
    const { view } = await filled()
    await leave(path)
    expect(view.path()).toBe(`${path}/new`)
  })

  it('says what others see of a private account, where there are others', async () => {
    const api = new SplitsApi()
    const own = api.capabilities[shell.ids.personal]!
    api.capabilities[shell.ids.personal] = { ...own, limits: { ...own.limits, members: { used: 3, limit: 5, period: null } } }
    const view = await openPage(`${path}/new`, api)
    expect(view.has('others-see')).toBe(false)
    await view.account('account', 'Savings')
    expect(view.text('others-see')).toContain('but not the account')
  })
})

describe('a recorded cost', () => {
  const from = (id: string) => `${path}/new?transaction=${id}`

  it('keeps its amount, its account and its category', async () => {
    const api = new SplitsApi()
    const view = await openPage(from(transactionIds.lunch), api)
    expect(view.field('title')).toBe('Lunch with Omar')
    expect(view.text('recorded')).toBe('EGP 125.50 from Pocket, 22 Dec 2026')
    expect(view.has('account-picker')).toBe(false)
    await view.add('Karim')
    expect(view.figure('back')).toBe('EGP 62.75')
    await view.submit('split-form')
    expect(api.calls('POST', '/shared-expenses')[0]!.body).toEqual({ title: 'Lunch with Omar', transaction_id: transactionIds.lunch, split_method: 'equal', shares: [{ contact_id: null }, { contact_id: ids.karim }] })
  })

  it('is not offered twice', async () => {
    const view = await openPage(from(ids.dinnerMoney), new SplitsApi())
    expect(view.text('no-split')).toContain('shared with others')
    expect(view.has('split-form')).toBe(false)
  })

  it('says when it is gone', async () => {
    expect((await openPage(from('01jnothere'), new SplitsApi())).has('split-form')).toBe(false)
  })
})

describe('one that is split', () => {
  const one = `${path}/${ids.dinner}`

  it('says how each stands, and takes what is paid back', async () => {
    const view = await openPage(one, withPaid())
    expect([view.figure('paid'), view.figure('own'), view.figure('back'), view.figure('open')]).toEqual(['EGP 1,350', 'EGP 450', 'EGP 900', 'EGP 800'])
    const sara = view.wrapper.get(`[data-share="${ids.sara}"]`)
    expect(wordsOf(sara.element)).toContain('EGP 350 left of EGP 450')
    expect(wordsOf(view.wrapper.get(`[data-share="${ids.youssef}"]`).element)).toContain('owes you')
    expect(sara.get('[data-testid="share-pay"]').attributes('href')).toBe(`/en/app/dues/${ids.saraPart}/pay`)
    expect(view.get('split-transaction').attributes('href')).toBe(`/en/app/transactions/${ids.dinnerMoney}`)
    // Something is paid: it says why it stays.
    expect(view.has('split-remove')).toBe(false)
    expect(view.text('why-not')).toContain('somebody paid their part')
  })

  it.each<[string, string, string, string]>([
    ['alone', 'split', '', `/en/app/transactions/${ids.dinnerMoney}`],
    ['with the expense', 'both', 'true', path],
  ])('is removed %s', async (_name, choice, cancels, to) => {
    const api = new SplitsApi()
    const view = await openPage(one, api)
    await view.press('split-remove')
    await view.dialog().get(`input[value="${choice}"]`).setValue(true)
    await view.inDialog('confirm')
    expect(api.calls('DELETE', `/shared-expenses/${ids.dinner}`)[0]!.query.get('cancel_transaction') ?? '').toBe(cancels)
    await arrive(to)
    expect(view.toasts()).toContain('The split is removed')
  })

  it('knows that it is removed when no answer came', async () => {
    const view = await openPage(one, new SplitsApi())
    const lost = loseAnswers('DELETE', `/shared-expenses/${ids.dinner}`)
    await view.press('split-remove')
    await view.inDialog('confirm')
    lost.stop()
    await arrive(`/en/app/transactions/${ids.dinnerMoney}`)
  })

  it('says why it is not removed, with what is there now', async () => {
    const api = new SplitsApi()
    const view = await openPage(one, api)
    api.contactsApi.pay(api.due(ids.saraPart), [payment('01jpay00000000000000000009', egp(10_000))])
    await view.press('split-remove')
    await view.inDialog('confirm')
    expect(view.text('remove-error')).toContain('Something was paid of this amount')
    expect(view.figure('open')).toBe('EGP 800')
  })

  it('is changed: only what changed is sent', async () => {
    const api = new SplitsApi()
    const view = await openPage(`${one}/edit`, api)
    expect(view.text('recorded')).toBe('EGP 1,350 from Pocket, 19 Dec 2026')
    await view.fill({ title: 'Dinner' })
    await view.submit('split-form')
    expect(api.calls('PATCH', `/shared-expenses/${ids.dinner}`)[0]!.body).toEqual({ title: 'Dinner' })
    await arrive(one)
  })

  it('takes somebody out and changes the category', async () => {
    const api = new SplitsApi()
    const view = await openPage(`${one}/edit`, api)
    await view.takeOut(ids.youssef)
    expect(view.figure('back')).toBe('EGP 675')
    await view.pick(view.get('category-picker').element, 'Groceries')
    await view.submit('split-form')
    expect(api.calls('PATCH', `/shared-expenses/${ids.dinner}`)[0]!.body).toEqual({ category_id: categoryIds.groceries, split_method: 'equal', shares: [{ contact_id: null }, { contact_id: ids.sara }] })
  })

  it('keeps whoever paid something, and says so when somebody pays meanwhile', async () => {
    const api = withPaid()
    const view = await openPage(`${one}/edit`, api)
    expect(view.share(ids.sara)).toContain('EGP 100 of it is paid')
    expect(view.wrapper.find(`[data-contact="${ids.sara}"] [data-testid="take-out"]`).exists()).toBe(false)
    api.contactsApi.pay(api.due(ids.youssefPart), [payment('01jpay00000000000000000008', egp(5_000))])
    await view.takeOut(ids.youssef)
    await view.submit('split-form')
    expect(view.text('form-error')).toContain('Something was paid of this amount')
    expect(document.activeElement).not.toBe(document.body)
  })

  it('finds out that a change was made when no answer came', async () => {
    const view = await openPage(`${one}/edit`, new SplitsApi())
    const lost = loseAnswers('PATCH', `/shared-expenses/${ids.dinner}`)
    await view.takeOut(ids.youssef)
    await view.submit('split-form')
    lost.stop()
    await arrive(one)
  })

  it('leaves out whoever paid when it was split without them, until they are counted in', async () => {
    const api = new SplitsApi()
    api.splits = api.splits.map((split) => ({ ...split, shares: split.shares.filter((share) => share.contact).map((share) => ({ ...share, amount: 67_500 })) }))
    const view = await openPage(`${one}/edit`, api)
    expect(view.figure('own')).toBe('EGP 0')
    await view.press('count-me')
    expect(view.figure('own')).toBe('EGP 450')
  })

  it('has no buttons for a viewer', async () => {
    const api = new SplitsApi(peopleViewer().capabilities[shell.ids.personal]!.permissions)
    const view = await openPage(one, api)
    for (const button of ['split-edit', 'split-remove', 'share-pay', 'why-not']) expect(view.has(button)).toBe(false)
  })
})

describe('the list', () => {
  it('has what still comes back, and with whom', async () => {
    const view = await openPage(path, new SplitsApi())
    expect(wordsOf(view.wrapper.get(`[data-split-id="${ids.dinner}"]`).element)).toBe('Dinner by the Nile with Sara and Youssef · 19 Dec 2026 EGP 900 still owed of EGP 900')
  })

  it('shows only what is asked for, in the address', async () => {
    const api = new SplitsApi()
    const view = await openPage(path, api)
    await view.click(view.wrapper.get('[data-chip="settled"]').element)
    await arrive(`${path}?show=settled`)
    expect(api.calls('GET', '/shared-expenses').at(-1)!.query.get('filter[status]')).toBe('settled')
    expect(view.wrapper.text()).toContain('Nothing is paid back in full yet.')
  })

  it('says what this is when there is none', async () => {
    const api = new SplitsApi()
    api.splits = []
    const view = await openPage(path, api)
    expect(view.wrapper.text()).toContain('Did you pay for others too?')
    expect(view.has('add-split')).toBe(true)
  })

  it('is closed to who may not see one of what it is made of', async () => {
    const api = new SplitsApi(everyKey.filter((key) => key !== 'dues.view'))
    await openPage(path, api)
    expect(api.calls('GET', '/shared-expenses')).toHaveLength(0)
  })
})
