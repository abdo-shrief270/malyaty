import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAccounts, useRouter, useSession, useWorkspaces } from '#imports'
import * as shell from '../../../tests/fixtures/data'
import { fail, noContent, ok } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import type { Account } from '#layers/accounts/app/types/accounts'
import * as data from './fixtures/accounts'
import { AccountsApi, company, viewer } from './support/accounts-api'

// The pages under /app/accounts and the dashboard widget.
isolateTests()
beforeEach(() => void vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-22T09:00:00Z') }))
afterEach(() => vi.restoreAllMocks())

const path = '/en/app/accounts'
const { ids } = data
type View = Awaited<ReturnType<typeof open>>

const click = async (view: View, testId: string) => {
  const button = view.get(testId)
  ;(button.element as HTMLElement).focus()
  await button.trigger('click')
  await settle()
}
const dialog = (view: View) => view.wrapper.get('dialog[open]')
const hasDialog = (view: View) => view.wrapper.find('dialog[open]').exists()
const inDialog = async (view: View, testId: string) => {
  await dialog(view).get(`[data-testid="${testId}"]`).trigger('click')
  await settle()
}
/** The answer to "Leave without saving?". */
const answer = async (view: View, testId: 'cancel' | 'confirm') => {
  await view.get('unsaved').get(`[data-testid="${testId}"]`).trigger('click')
  await settle()
}
const submit = async (view: View) => {
  await dialog(view).get('form').trigger('submit')
  await settle()
}
/** Browsers take the focus from a button that goes off while it is sent. */
const submitWithButton = async (view: View) => {
  ;(document.activeElement as HTMLElement | null)?.blur()
  await submit(view)
}
const type = async (view: View, name: string, value: string) => {
  await dialog(view).get(`input[name="${name}"]`).setValue(value)
  await settle()
}
const choose = async (view: View, kind: string) => {
  await dialog(view).get(`[data-testid="type-${kind}"]`).setValue()
  await settle()
}
const currency = async (view: View, code: string) => {
  await type(view, 'currency', code)
  await dialog(view).get('input[name="currency"]').trigger('keydown', { key: 'Enter' })
  await settle()
}
const row = (view: View, id: string) => view.wrapper.get(`[data-account-id="${id}"]`)
/** The words as they stand apart on the page: what is in another element is another word. */
function words(item: { element: Node }): string {
  const parts: string[] = []
  const walk = (node: Node): void => (node.nodeType === Node.TEXT_NODE ? void parts.push(node.textContent ?? '') : node.childNodes.forEach(walk))
  walk(item.element)
  return parts.join(' ').replace(/\s+/g, ' ').trim()
}
const shown = (view: View) => view.get('accounts').findAll('[data-account-id]').map((item) => item.attributes('data-account-id'))
const toasts = (view: View) => view.get('toasts').text()
const focused = () => document.activeElement?.getAttribute('data-testid')
const lost = () => {
  throw new TypeError('Failed to fetch')
}
/** The change is made, and its answer never arrives. */
const loseAnswer = (api: AccountsApi, method: string, route: string, change: (account: Account) => Partial<Account> | null) =>
  api.on(method, route, (_request, [id]) => {
    api.accounts = api.accounts.flatMap((item) => {
      if (item.id !== id) return [item]
      const changed = change(item)
      return changed ? [{ ...item, ...changed }] : []
    })
    return lost()
  })
/** Bidi marks around a name are not for reading. */
const plain = (text: string) => text.replace(/[\u2066-\u2069]/g, '')
const only = (changes: Parameters<typeof data.account>[0]) => new AccountsApi(data.allKeys, [data.account(changes)])
const allowed = (can: Partial<typeof data.everything>) => new AccountsApi(data.allKeys, data.accounts.map((item) => ({ ...item, can: { ...data.nothing, ...can } })))

describe('the list', () => {
  it('is in the navigation under the key the API sends', async () => {
    const view = await open(path, new AccountsApi())
    const entry = view.get('app-nav').get('[data-nav-key="accounts"]')
    expect(entry.text()).toBe('Accounts')
    expect(entry.attributes('href')).toBe(path)
  })

  it('shows the accounts in use in groups, each with its balance in its own currency', async () => {
    const api = new AccountsApi()
    const view = await open(path, api)
    expect(view.wrapper.findAll('[data-group]').map((item) => item.attributes('data-group'))).toEqual(['money', 'wallets', 'cards'])
    expect(shown(view)).toEqual([ids.cash, ids.bank, ids.savings, ids.dollars, ids.wallet, ids.card])
    expect(words(row(view, ids.bank))).toContain('CIB · ends in 4821')
    expect(words(row(view, ids.bank))).toContain('EGP 18,450.50')
    expect(words(row(view, ids.dollars))).toContain('USD 1,200')
    expect(row(view, ids.bank).get('a').attributes('href')).toBe(`${path}/${ids.bank}`)
    expect(api.calls('GET', '/accounts')).toHaveLength(2)
  })

  it('marks a private account with a word, and says what is owed on a card without a minus', async () => {
    const view = await open(path, new AccountsApi())
    expect(row(view, ids.savings).get('[data-testid="private-mark"]').text()).toBe('Private')
    expect(row(view, ids.bank).find('[data-testid="private-mark"]').exists()).toBe(false)
    expect(words(row(view, ids.card))).toContain('You owe EGP 3,750.25')
    expect(row(view, ids.card).text()).not.toContain('-')
  })

  it.each([
    ['nothing owed', { type: 'credit_card' as const, amount: 0 }, 'Nothing to pay'],
    ['paid too much', { type: 'credit_card' as const, amount: 5_000 }, 'Paid more than you owed EGP 50'],
    ['an overdrawn bank account', { type: 'bank' as const, amount: -5_000 }, 'Below zero EGP -50'],
    ['the largest balance', { type: 'bank' as const, amount: Number.MAX_SAFE_INTEGER }, 'EGP 90,071,992,547,409.91'],
  ])('says %s', async (_name, account, text) => {
    const view = await open(path, only(account))
    expect(words(row(view, ids.cash))).toContain(text)
  })

  it('shows the total of the API as the one large number, and what it means', async () => {
    const api = new AccountsApi()
    api.totals = data.totals()
    const view = await open(path, api)
    expect(words(view.get('accounts-total'))).toContain('You have now EGP 140,946.25 after taking off the EGP 3,750.25 you owe')
    expect(view.get('total-converted').text()).toBe('Other currencies are counted at the rates of 22 Dec 2026.')
    expect(view.find('total-private').exists()).toBe(true)
    expect(view.find('total-missing').exists()).toBe(false)
    expect(api.calls('GET', '/accounts').map((call) => call.query.get('filter[is_archived]')).sort()).toEqual(['false', 'true'])
  })

  it('names the currencies that are not in the total', async () => {
    const api = new AccountsApi()
    api.totals = data.totals({ missing_currencies: ['SDG', 'IRR'] })
    const view = await open(path, api)
    expect(view.get('total-missing').text()).toContain('Not in this total: Sudanese Pound and Iranian Rial. We could not convert them to Egyptian Pound.')
    expect(view.get('total-missing').get('a').attributes('href')).toBe('/en/app/settings/exchange-rates')
  })

  it('shows no figure when nothing could be converted, only what is missing', async () => {
    const api = only({ currency: 'SDG', amount: 5_000, visibility: 'private' })
    const view = await open(path, api)
    expect(view.find('account-figure').exists()).toBe(false)
    expect(words(view.get('accounts-total'))).toMatch(/^There is no total We could not convert Sudanese Pound to Egyptian Pound, so we cannot add up your accounts\. See exchange rates$/)
    // One in the archive does not make a total either; one in use does, also when it is empty.
    api.accounts = [...api.accounts, data.account({ id: ids.oldBank, is_archived: true })]
    await useAccounts().refresh()
    await settle()
    expect(view.find('account-figure').exists()).toBe(false)
    api.accounts = [...api.accounts, data.account({ id: ids.bank })]
    await useAccounts().refresh()
    await settle()
    expect(words(view.get('account-figure'))).toBe('EGP 0')
    expect(view.get('total-missing').text()).toContain('Not in this total: Sudanese Pound.')
  })

  it('says it when more is owed than there is', async () => {
    const api = new AccountsApi()
    api.totals = data.totals({ assets: data.egp(100_000), debts: data.egp(-250_000), net: data.egp(-150_000), is_converted: false, rates_on: null })
    const view = await open(path, api)
    expect(words(view.get('accounts-total'))).toContain('You owe more than you have, by EGP 1,500 You have EGP 1,000 and you owe EGP 2,500.')
  })

  it('keeps the archive apart', async () => {
    const view = await open(path, new AccountsApi())
    expect(view.get('archive-toggle').text()).toBe('Archived (2)')
    expect(view.find('archive').exists()).toBe(false)
    await click(view, 'archive-toggle')
    expect(view.get('archive-toggle').attributes('aria-expanded')).toBe('true')
    expect(view.get('archive').findAll('[data-account-id]').map((item) => item.attributes('data-account-id'))).toEqual([ids.oldBank, ids.oldCard])
  })

  it('loads every page', async () => {
    const api = new AccountsApi()
    api.pageSize = 2
    const view = await open(path, api)
    expect(shown(view)).toHaveLength(6)
    expect(api.calls('GET', '/accounts')).toHaveLength(4)
  })

  it('gives a viewer the list without controls', async () => {
    const view = await open(path, viewer())
    expect(shown(view)).toHaveLength(6)
    expect(view.find('add-account').exists()).toBe(false)
  })

  it('says so to who may not see accounts, and asks for nothing', async () => {
    const api = new AccountsApi([])
    for (const address of [path, `${path}/${ids.bank}`]) {
      const view = await open(address, api)
      expect(view.find('no-access').exists()).toBe(true)
      view.wrapper.unmount()
    }
    expect(api.calls('GET', '/accounts')).toHaveLength(0)
  })

  it('has its loading, error and empty states', async () => {
    const api = new AccountsApi(data.allKeys, []).on('GET', '/accounts', fail(500, 'server_error'))
    const view = await open(path, api)
    expect(view.find('error-state').exists()).toBe(true)
    api.on('GET', '/accounts', ok({ data: [], meta: { next_cursor: null, totals: data.totals({ net: data.egp(0) }) } }))
    await view.get('error-state').get('button').trigger('click')
    expect(view.find('loading').exists()).toBe(true)
    await settle()
    expect(view.get('empty-state').text()).toContain('You have no accounts here yet.')
    await view.get('empty-state').get('button').trigger('click')
    await settle()
    expect(dialog(view).text()).toContain('New account')
  })

  it('has nothing to offer a viewer of an empty workspace', async () => {
    const view = await open(path, new AccountsApi(['accounts.view'], []))
    expect(view.get('empty-state').text()).toBe('There are no accounts here yet.')
  })

  it('is in Arabic without a prefix', async () => {
    const view = await open('/app/accounts', company())
    expect(view.wrapper.get('h1').text()).toBe('الحسابات')
    expect(words(row(view, ids.card))).toContain('عليك 3,750.25 ج.م')
    expect(words(row(view, ids.custody))).toContain('مع Sara Nabil')
    expect(row(view, ids.savings).get('[data-testid="private-mark"]').text()).toBe('خاص')
  })
})

describe('adding an account', () => {
  const start = async (api = new AccountsApi(), kind?: string) => {
    const view = await open(path, api)
    await click(view, 'add-account')
    if (kind) await choose(view, kind)
    return { view, api, sent: () => api.calls('POST', '/accounts').map((call) => call.body) }
  }

  it('asks for the type first, then for the rest', async () => {
    const { view, sent } = await start()
    expect(dialog(view).findAll('[data-testid="type-choice"] input').map((item) => item.attributes('value'))).toEqual(['cash', 'bank', 'wallet', 'credit_card'])
    expect(dialog(view).find('input[name="name"]').exists()).toBe(false)
    expect(dialog(view).text()).toContain('The type cannot be changed later.')
    await submit(view)
    expect(dialog(view).text()).toContain('Choose what kind of account it is.')
    await choose(view, 'cash')
    expect(dialog(view).find('input[name="last_four"]').exists()).toBe(false)
    await submit(view)
    expect(dialog(view).text()).toContain('Write a name.')
    expect(document.activeElement?.getAttribute('name')).toBe('name')
    expect(sent()).toEqual([])
  })

  it('adds a bank account in the currency of the workspace', async () => {
    const { view, sent } = await start(new AccountsApi(), 'bank')
    await type(view, 'name', ' Main ')
    await type(view, 'opening_balance', '1,250.50')
    await type(view, 'opening_on', '2026-12-20')
    await type(view, 'institution', 'QNB')
    await type(view, 'last_four', '٤٨٢١')
    await submit(view)
    expect(sent()).toEqual([
      { type: 'bank', name: 'Main', currency: 'EGP', opening_balance: data.egp(125_050), opening_on: '2026-12-20', institution: 'QNB', last_four: '4821', visibility: 'workspace', include_in_safe_to_spend: true },
    ])
    expect(hasDialog(view)).toBe(false)
    expect(toasts(view)).toContain('Main was added.')
    expect(view.get('accounts').text()).toContain('Main')
    expect(focused()).toBe('add-account')
    expect(view.find('modules-notice').exists()).toBe(false)
  })

  it('goes to the first account when the empty page that opened the form is gone', async () => {
    const view = await open(path, new AccountsApi(data.allKeys, []))
    const button = view.get('empty-state').get('button')
    ;(button.element as HTMLElement).focus()
    await button.trigger('click')
    await settle()
    await choose(view, 'cash')
    await type(view, 'name', 'Home')
    await submit(view)
    expect(document.activeElement?.closest('[data-account-id]')?.textContent).toContain('Home')
  })

  it('leaves the day to the API when it is today, and sends no balance as zero', async () => {
    const { view, sent } = await start(new AccountsApi(), 'cash')
    await type(view, 'name', 'Home')
    await submit(view)
    expect(sent()[0]).toEqual({ type: 'cash', name: 'Home', currency: 'EGP', opening_balance: data.egp(0), institution: null, last_four: null, visibility: 'workspace', include_in_safe_to_spend: true })
  })

  it('asks what is owed on a card as a positive number and sends a negative one', async () => {
    const { view, sent } = await start(new AccountsApi(), 'credit_card')
    expect(dialog(view).text()).toContain('How much do you owe on it now?')
    await type(view, 'name', 'Blue')
    await type(view, 'opening_balance', '-300')
    await submit(view)
    expect(dialog(view).text()).toContain('without a minus sign')
    expect(sent()).toEqual([])
    await type(view, 'opening_balance', '300')
    await submit(view)
    expect(sent()[0]).toMatchObject({ opening_balance: data.egp(-30_000), include_in_safe_to_spend: false })
    expect(words(view.get('accounts'))).toContain('You owe EGP 300')
  })

  it('never sends a card or account number', async () => {
    const { view, sent } = await start(new AccountsApi(), 'credit_card')
    await type(view, 'name', 'Blue')
    await type(view, 'last_four', '5078031248210077')
    expect(dialog(view).text()).toContain('Write only the last four digits, never the whole number.')
    await submit(view)
    await type(view, 'last_four', '0077')
    await type(view, 'institution', 'CIB 5078031248210077')
    expect(dialog(view).text()).toContain('Write only the name here')
    await submit(view)
    expect(sent()).toEqual([])
  })

  it('keeps what was typed for a bank out of a cash account', async () => {
    const { view, sent } = await start(new AccountsApi(), 'bank')
    await type(view, 'name', 'Main')
    await type(view, 'last_four', '4821')
    await choose(view, 'cash')
    await submit(view)
    expect(sent()[0]).toMatchObject({ type: 'cash', last_four: null, institution: null })
  })

  it('refuses a day to come', async () => {
    const { view, sent } = await start(new AccountsApi(), 'cash')
    await type(view, 'name', 'Home')
    await type(view, 'opening_on', '2026-12-23')
    await submit(view)
    expect(dialog(view).text()).toContain('Choose a day until today.')
    expect(sent()).toEqual([])
  })

  it('adds a private one, which switches nothing on', async () => {
    const { view, sent } = await start(new AccountsApi(), 'bank')
    await type(view, 'name', 'Mine')
    await currency(view, 'USD')
    await dialog(view).get('select[name="visibility"]').setValue('private')
    expect(dialog(view).text()).toContain('Nobody else sees it, not even who manages the workspace.')
    await submit(view)
    expect(sent()[0]).toMatchObject({ currency: 'USD', visibility: 'private' })
    expect(view.find('modules-notice').exists()).toBe(false)
  })

  it('shows refusals at their fields, and others over the form', async () => {
    const { view, api } = await start(new AccountsApi(), 'cash')
    await type(view, 'name', 'Home')
    api.on('POST', '/accounts', fail(422, 'validation_failed', { fields: { name: ['This name is odd.'], opening_balance: ['Too much.'] } }))
    await submit(view)
    for (const text of ['This name is odd.', 'Too much.']) expect(dialog(view).text()).toContain(text)
    expect(view.find('account-form-error').exists()).toBe(false)
    api.on('POST', '/accounts', fail(403, 'forbidden', {}, 'Your role does not allow this.'))
    await submitWithButton(view)
    expect(view.get('account-form-error').text()).toContain('Your role does not allow this.')
    // The button lost the focus while it was off.
    expect(focused()).toBe('account-save')
  })

  it.each([
    ['no connection', lost],
    ['a server error', () => fail(502, 'server_error')],
    ['an empty answer', () => ({ status: 201 })],
  ])('says that it may be there after %s, and shows the list as it is now', async (_name, answer) => {
    const { view, api } = await start(new AccountsApi(), 'cash')
    api.on('POST', '/accounts', () => {
      api.accounts = [...api.accounts, data.account({ id: ids.unknown, name: 'Home', sort: 50 })]
      return answer()
    })
    await type(view, 'name', 'Home')
    await submit(view)
    expect(view.get('account-unsure').text()).toContain('Home may have been added.')
    expect(shown(view)).toContain(ids.unknown)
    // Still there to be sent again, and not lost without a word.
    expect((dialog(view).get('input[name="name"]').element as HTMLInputElement).value).toBe('Home')
  })

  it('does not lose what was typed without a word', async () => {
    const { view } = await start()
    await inDialog(view, 'account-cancel')
    expect(hasDialog(view)).toBe(false)
    expect(focused()).toBe('add-account')

    await click(view, 'add-account')
    await choose(view, 'cash')
    await type(view, 'name', 'Home')
    await dialog(view).trigger('cancel')
    await settle()
    expect(view.get('unsaved').get('[data-testid="cancel"]').text()).toBe('Keep writing')
    await answer(view, 'cancel')
    expect((dialog(view).get('input[name="name"]').element as HTMLInputElement).value).toBe('Home')
    // The ground around the dialog is the dialog element itself.
    await dialog(view).trigger('click')
    await settle()
    await answer(view, 'confirm')
    expect(hasDialog(view)).toBe(false)
    await click(view, 'add-account')
    expect(dialog(view).find('input[name="name"]').exists()).toBe(false)
  })

  it('asks before what was typed is left behind with the page or the tab', async () => {
    const { view } = await start(new AccountsApi(), 'cash')
    const closing = () => {
      const event = new Event('beforeunload', { cancelable: true })
      window.dispatchEvent(event)
      return event.defaultPrevented
    }
    expect(closing()).toBe(false)
    await type(view, 'name', 'Home')
    expect(closing()).toBe(true)
    const leaving = useRouter().push(`${path}/${ids.bank}`)
    await settle()
    await answer(view, 'cancel')
    await leaving
    expect(view.path()).toBe(path)
    expect((dialog(view).get('input[name="name"]').element as HTMLInputElement).value).toBe('Home')
    const again = useRouter().push(`${path}/${ids.bank}`)
    await settle()
    await answer(view, 'confirm')
    await again
    expect(view.path()).toBe(`${path}/${ids.bank}`)
    expect(closing()).toBe(false)
  })

  it('says so when another workspace is opened over it', async () => {
    const { view, sent } = await start(new AccountsApi(), 'cash')
    await type(view, 'name', 'Home')
    await useWorkspaces().open(shell.ids.shop)
    await settle()
    expect(toasts(view)).toContain('What you typed was not saved.')
    expect(sent()).toEqual([])
  })
})

describe('a custody', () => {
  it('is offered in a company only, with who holds it', async () => {
    const api = company()
    const view = await open(path, api)
    await click(view, 'add-account')
    await choose(view, 'custody')
    const holder = dialog(view).get('select[name="holder_user_id"]')
    expect(holder.findAll('option').map((option) => option.text())).toEqual(['Choose a member', 'Sara Nabil', shell.user.name])
    expect(dialog(view).text()).toContain('This cannot be changed later.')
    expect(dialog(view).find('select[name="visibility"]').exists()).toBe(false)
    await type(view, 'name', 'Tools')
    await submit(view)
    expect(dialog(view).text()).toContain('Choose who holds the money.')
    await holder.setValue(data.sara)
    await submit(view)
    expect(api.calls('POST', '/accounts')[0]?.body).toEqual({
      type: 'custody', name: 'Tools', currency: 'EGP', opening_balance: data.egp(0), institution: null, last_four: null, holder_user_id: data.sara, include_in_safe_to_spend: false,
    })
  })

  it('can be added only for themselves by who may not see the members', async () => {
    const api = company()
    api.capabilities[shell.ids.shop]!.permissions = data.allKeys
    const view = await open(path, api)
    await click(view, 'add-account')
    await choose(view, 'custody')
    expect((dialog(view).get('select[name="holder_user_id"]').element as HTMLSelectElement).value).toBe(shell.ids.user)
    expect(api.calls('GET', '/members')).toHaveLength(0)
  })
})

describe('what a new account switches on', () => {
  const addDollars = async (api: AccountsApi) => {
    const view = await open(path, api)
    await click(view, 'add-account')
    await choose(view, 'bank')
    await type(view, 'name', 'Dollars too')
    await currency(view, 'USD')
    await submit(view)
    return view
  }

  it('is said, asked for again in the capabilities, and undone', async () => {
    const api = new AccountsApi()
    const view = await addDollars(api)
    expect(view.get('modules-notice').text()).toContain('this is on for the workspace now: More than one currency.')
    expect(api.calls('GET', '/me/capabilities')).toHaveLength(2)
    // It is there on the page of the account as well.
    await useRouter().push(`${path}/${ids.bank}`)
    await settle()
    await click(view, 'modules-undo')
    expect(api.calls('PATCH', '/modules/multi_currency')[0]?.body).toEqual({ enabled: false })
    expect(api.calls('GET', '/me/capabilities')).toHaveLength(3)
    expect(view.find('modules-notice').exists()).toBe(false)
    expect(toasts(view)).toContain('More than one currency is off.')
    expect(focused()).toBe('back')
  })

  it('stays with the reason when the undo is refused', async () => {
    const api = new AccountsApi().on('PATCH', '/modules/*', fail(409, 'module_required', { dependants: ['invoicing'] }))
    const view = await addDollars(api)
    await click(view, 'modules-undo')
    expect(view.get('modules-error').text()).toContain('Still needed by: Invoices')
    await click(view, 'modules-dismiss')
    expect(view.find('modules-notice').exists()).toBe(false)
    expect(focused()).toBe('add-account')
  })

  it('is told without the undo to who may not switch features', async () => {
    const api = new AccountsApi()
    const mine = api.capabilities[shell.ids.personal]!
    mine.permissions = mine.permissions.filter((key) => key !== 'entitlements.manage')
    const view = await addDollars(api)
    expect(view.find('modules-notice').exists()).toBe(true)
    expect(view.find('modules-undo').exists()).toBe(false)
  })
})

describe('the page of an account', () => {
  const at = (id: string) => `${path}/${id}`

  it('shows the balance and what is known about it', async () => {
    const view = await open(at(ids.bank), new AccountsApi())
    expect(view.wrapper.get('h1').text()).toBe('Salary')
    expect(words(view.get('account-balance'))).toContain('Balance now EGP 18,450.50')
    const details = words(view.get('account-details'))
    for (const text of ['Balance at the start EGP 10,000 on 1 Dec 2026', 'Type Bank account', 'Bank or provider CIB', 'Last four digits 4821', 'Currency EGP · Egyptian Pound', 'Counted in what you can spend Yes']) expect(details).toContain(text)
    expect(view.get('back').attributes('href')).toBe(path)
  })

  it('says what is owed on a card, and who holds a custody', async () => {
    const card = await open(at(ids.card), new AccountsApi())
    expect(words(card.get('account-balance'))).toMatch(/^You owe EGP 3,750\.25\b/)
    expect(words(card.get('account-details'))).toContain('Owed at the start EGP 3,750.25')
    card.wrapper.unmount()
    const held = await open(at(ids.custody), company())
    expect(held.get('account-balance').text()).toContain('With Sara Nabil')
  })

  it.each([
    { of: 'bank', rights: ['transactions.view', 'transactions.create'], ways: ['', '/new'] },
    { of: 'bank', rights: ['transactions.view'], ways: ['', null] },
    { of: 'bank', rights: ['transactions.create'], ways: [null, null] },
    { of: 'bank', rights: [], ways: [null, null] },
    // Nothing is recorded in the archive.
    { of: 'oldBank', rights: ['transactions.view', 'transactions.create'], ways: ['', null] },
  ] as const)('leads from $of to what is recorded in it, and to a new one, with the rights $rights', async ({ of, rights, ways }) => {
    const view = await open(at(ids[of]), new AccountsApi([...data.allKeys, ...rights]))
    const found = ['account-transactions', 'account-add-transaction'].map((way) => (view.find(way).exists() ? view.get(way).attributes('href') : null))
    expect(found).toEqual(ways.map((way) => (way === null ? null : `/en/app/transactions${way}?account=${ids[of]}`)))
  })

  it.each([
    { of: 'card', rights: ['credit_cards.view'], is: true },
    { of: 'card', rights: [], is: false },
    { of: 'bank', rights: ['credit_cards.view'], is: false },
  ] as const)('leads from $of to the page of the card with the rights $rights: $is', async ({ of, rights, is }) => {
    const view = await open(at(ids[of]), new AccountsApi([...data.allKeys, ...rights]))
    expect(view.find('account-card').exists()).toBe(is)
    if (is) expect(view.get('account-card').attributes('href')).toBe(`/en/app/cards/${ids[of]}`)
  })

  it('goes from an account that is not there any more with the focus', async () => {
    const api = new AccountsApi()
    const view = await open(at(ids.bank), api)
    ;(view.get('account-edit').element as HTMLElement).focus()
    api.accounts = api.accounts.filter((item) => item.id !== ids.bank)
    await useAccounts().refresh()
    await settle()
    expect(view.find('account-missing').exists()).toBe(true)
    expect(focused()).toBe('back')
  })

  it('gives a viewer no controls, and says it when the account is not there', async () => {
    const api = viewer()
    const view = await open(at(ids.bank), api)
    for (const control of ['account-edit', 'account-archive', 'account-remove', 'account-sharing']) expect(view.find(control).exists()).toBe(false)
    await useRouter().push(at(ids.unknown))
    await settle()
    expect(view.get('account-missing').text()).toContain('This account is not here')
  })

  it.each([
    [{ update: true }, ['account-edit']],
    [{ archive: true }, ['account-archive']],
    [{ delete: true }, ['account-remove']],
    [{ change_visibility: true }, ['account-hide']],
  ])('follows `can`: %o', async (can, controls) => {
    const view = await open(at(ids.bank), allowed(can))
    expect(['account-edit', 'account-archive', 'account-restore', 'account-remove', 'account-hide', 'account-share'].filter((control) => view.find(control).exists())).toEqual(controls)
  })

  it('has its error state', async () => {
    const api = new AccountsApi().on('GET', '/accounts', fail(500, 'server_error'))
    const view = await open(at(ids.bank), api)
    expect(view.find('error-state').exists()).toBe(true)
    expect(view.find('account-missing').exists()).toBe(false)
  })

  it('sends only what changed', async () => {
    const api = new AccountsApi()
    const view = await open(at(ids.bank), api)
    await click(view, 'account-edit')
    expect(dialog(view).get('[data-testid="type-fixed"]').text()).toContain('The type cannot be changed.')
    expect((dialog(view).get('input[name="opening_balance"]').element as HTMLInputElement).value).toBe('10,000')
    await submit(view)
    expect(hasDialog(view)).toBe(false)
    expect(api.calls('PATCH', `/accounts/${ids.bank}`)).toHaveLength(0)

    await click(view, 'account-edit')
    await type(view, 'name', 'Pay')
    await type(view, 'opening_balance', '9000')
    await type(view, 'last_four', '')
    await submit(view)
    expect(api.calls('PATCH', `/accounts/${ids.bank}`)[0]?.body).toEqual({ name: 'Pay', opening_balance: data.egp(900_000), last_four: null })
    expect(view.wrapper.get('h1').text()).toBe('Pay')
    expect(words(view.get('account-balance'))).toContain('EGP 17,450.50')
    expect(focused()).toBe('account-edit')
  })

  it('changes what is owed on a card as a positive number', async () => {
    const api = new AccountsApi()
    const view = await open(at(ids.card), api)
    await click(view, 'account-edit')
    expect((dialog(view).get('input[name="opening_balance"]').element as HTMLInputElement).value).toBe('3,750.25')
    await type(view, 'opening_balance', '100')
    await submit(view)
    expect(api.calls('PATCH', `/accounts/${ids.card}`)[0]?.body).toEqual({ opening_balance: data.egp(-10_000) })
  })

  it('sends the opening balance with another currency, and says when that cannot change', async () => {
    const api = new AccountsApi().on('PATCH', '/accounts/*', fail(409, 'account_in_use'))
    const view = await open(at(ids.bank), api)
    await click(view, 'account-edit')
    await currency(view, 'KWD')
    await submit(view)
    expect(api.calls('PATCH', `/accounts/${ids.bank}`)[0]?.body).toEqual({ currency: 'KWD', opening_balance: { amount: 10_000_000, currency: 'KWD' } })
    expect(dialog(view).text()).toContain('its currency cannot change')
  })

  it('does not undo what somebody else changed behind the open form', async () => {
    const api = new AccountsApi()
    const view = await open(at(ids.bank), api)
    await click(view, 'account-edit')
    api.accounts = api.accounts.map((item) => (item.id === ids.bank ? { ...item, name: 'Renamed', institution: 'QNB' } : item))
    await useAccounts().refresh()
    await settle()
    await type(view, 'last_four', '1111')
    await submit(view)
    expect(api.calls('PATCH', `/accounts/${ids.bank}`)[0]?.body).toEqual({ last_four: '1111' })
  })

  it('knows a change that was made although no answer came', async () => {
    const api = new AccountsApi()
    loseAnswer(api, 'PATCH', '/accounts/*', () => ({ name: 'Pay', opening_balance: data.egp(900_000) }))
    const view = await open(at(ids.bank), api)
    await click(view, 'account-edit')
    await type(view, 'name', 'Pay')
    await type(view, 'opening_balance', '9000')
    await submit(view)
    expect(hasDialog(view)).toBe(false)
    expect(toasts(view)).toContain('Saved.')
    expect(view.wrapper.get('h1').text()).toBe('Pay')
  })

  it.each([
    ['the newest account is as before', false],
    ['the newest account cannot be loaded', true],
  ])('says that a change may not be saved when %s, and keeps what was typed', async (_name, offline) => {
    const api = new AccountsApi().on('PATCH', '/accounts/*', lost)
    const view = await open(at(ids.bank), api)
    await click(view, 'account-edit')
    await type(view, 'name', 'Pay')
    if (offline) api.on('GET', '/accounts', fail(503, 'service_unavailable'))
    await submitWithButton(view)
    expect(view.get('account-unsure').text()).toContain('your changes may not be saved')
    expect((dialog(view).get('input[name="name"]').element as HTMLInputElement).value).toBe('Pay')
    expect(focused()).toBe('account-save')
  })

  it.each([
    ['archive', ids.bank, 'POST', '/accounts/*/archive', { is_archived: true }, 'was archived.'],
    ['restore', ids.oldBank, 'PATCH', '/accounts/*', { is_archived: false }, 'is back in the list.'],
    ['hide', ids.bank, 'PATCH', '/accounts/*', { visibility: 'private' as const }, 'Only you see'],
    ['share', ids.savings, 'PATCH', '/accounts/*', { visibility: 'workspace' as const }, 'is shared with the workspace now.'],
  ])('knows that %s was done although no answer came, and says when it cannot know', async (what, id, method, route, change, done) => {
    const use = async (view: View) => {
      await click(view, `account-${what}`)
      if (what !== 'restore') await inDialog(view, 'confirm')
    }
    const nothing = await open(at(id), new AccountsApi().on(method, route, lost))
    await use(nothing)
    const failure = what === 'restore' ? nothing.get('account-restore-error') : dialog(nothing)
    expect(failure.text()).toContain('this may not have been done')
    nothing.wrapper.unmount()

    const api = new AccountsApi()
    loseAnswer(api, method, route, () => change)
    const view = await open(at(id), api)
    await use(view)
    expect(hasDialog(view)).toBe(false)
    expect(view.find('account-restore-error').exists()).toBe(false)
    expect(toasts(view)).toContain(done)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('archives after saying what happens, and brings it back', async () => {
    const api = new AccountsApi()
    const view = await open(at(ids.bank), api)
    await click(view, 'account-archive')
    expect(dialog(view).text()).toContain('It leaves the lists and the total')
    expect(api.calls('POST', `/accounts/${ids.bank}/archive`)).toHaveLength(0)
    await inDialog(view, 'confirm')
    expect(view.get('account-archived').text()).toContain('Archived: not in the lists or the total')
    expect(plain(toasts(view))).toContain('Salary was archived.')
    expect(focused()).toBe('account-restore')
    await click(view, 'account-restore')
    expect(api.calls('PATCH', `/accounts/${ids.bank}`)[0]?.body).toEqual({ is_archived: false })
    expect(view.find('account-archived').exists()).toBe(false)
    expect(focused()).toBe('account-archive')
  })

  it('hides and shares, after saying who sees it then', async () => {
    const api = new AccountsApi()
    const view = await open(at(ids.bank), api)
    await click(view, 'account-hide')
    expect(dialog(view).text()).toContain('Only you will see this account and what is recorded in it.')
    await inDialog(view, 'confirm')
    expect(api.calls('PATCH', `/accounts/${ids.bank}`)[0]?.body).toEqual({ visibility: 'private' })
    expect(view.get('account-balance').get('[data-testid="private-mark"]').text()).toBe('Private: only you see it')
    expect(focused()).toBe('account-share')
    await click(view, 'account-share')
    expect(dialog(view).text()).toContain('will see this account, its balance and all its history.')
    await inDialog(view, 'confirm')
    expect(api.calls('PATCH', `/accounts/${ids.bank}`)[1]?.body).toEqual({ visibility: 'workspace' })
  })

  it('deletes one that nothing uses and goes back to the list', async () => {
    const view = await open(at(ids.bank), new AccountsApi())
    await click(view, 'account-remove')
    await inDialog(view, 'confirm')
    await vi.waitFor(() => expect(view.path()).toBe(path))
    await settle()
    expect(shown(view)).not.toContain(ids.bank)
    expect(toasts(view)).toContain('was deleted.')
    expect(focused()).toBe('add-account')
  })

  it('leads from "in use" to the archive', async () => {
    const api = new AccountsApi()
    api.used.add(ids.bank)
    const view = await open(at(ids.bank), api)
    await click(view, 'account-remove')
    await inDialog(view, 'confirm')
    expect(dialog(view).text()).toContain('cannot be deleted')
    expect(dialog(view).get('[data-testid="confirm"]').text()).toBe('Archive')
    await inDialog(view, 'confirm')
    expect(api.calls('POST', `/accounts/${ids.bank}/archive`)).toHaveLength(1)
    expect(view.find('account-archived').exists()).toBe(true)
  })

  it('offers no archive to who may not use it', async () => {
    const api = allowed({ delete: true })
    api.used.add(ids.bank)
    const view = await open(at(ids.bank), api)
    await click(view, 'account-remove')
    await inDialog(view, 'confirm')
    expect(dialog(view).text()).toContain('Ask somebody who manages the workspace')
    expect(dialog(view).get('[data-testid="confirm"]').attributes('disabled')).toBeDefined()
  })

  it.each([
    ['somebody else deleted', fail(404, 'not_found')],
    ['was deleted without an answer', fail(502, 'server_error')],
  ])('goes on to the list from an account that %s', async (_name, answer) => {
    const api = new AccountsApi().on('DELETE', '/accounts/*', () => {
      api.accounts = api.accounts.filter((item) => item.id !== ids.bank)
      return answer
    })
    const view = await open(at(ids.bank), api)
    await click(view, 'account-remove')
    await inDialog(view, 'confirm')
    await vi.waitFor(() => expect(view.path()).toBe(path))
    await settle()
    expect(toasts(view)).toContain('was deleted.')
    expect(shown(view)).not.toContain(ids.bank)
  })

  it('says when it cannot know whether an account was deleted', async () => {
    const view = await open(at(ids.bank), new AccountsApi().on('DELETE', '/accounts/*', lost))
    await click(view, 'account-remove')
    await inDialog(view, 'confirm')
    expect(dialog(view).text()).toContain('this may not have been done')
    expect(view.path()).toBe(at(ids.bank))
  })

  it('waits for the newest list when another load overtakes its own', async () => {
    const api = new AccountsApi()
    const view = await open(at(ids.bank), api)
    loseAnswer(api, 'POST', '/accounts/*/archive', () => ({ is_archived: true }))
    const accounts = useAccounts()
    const archiving = accounts.archive(ids.bank)
    await vi.waitFor(() => expect(api.calls('POST', `/accounts/${ids.bank}/archive`)).toHaveLength(1))
    void accounts.refresh()
    expect((await archiving).is_archived).toBe(true)
    await settle()
    expect(view.find('account-archived').exists()).toBe(true)
  })

  it('shows why it could not be brought back', async () => {
    const api = new AccountsApi().on('PATCH', '/accounts/*', fail(403, 'forbidden', {}, 'Your role does not allow this.'))
    const view = await open(at(ids.oldBank), api)
    await click(view, 'account-restore')
    expect(view.get('account-restore-error').text()).toBe('Your role does not allow this.')
  })
})

describe('the shared list', () => {
  it('keeps what a change answered when it cannot be loaded again, and says so', async () => {
    const api = new AccountsApi()
    const view = await open(`${path}/${ids.bank}`, api)
    api.on('GET', '/accounts', fail(503, 'service_unavailable'))
    await click(view, 'account-edit')
    await type(view, 'name', 'Pay')
    await submit(view)
    expect(view.wrapper.get('h1').text()).toBe('Pay')
    expect(view.get('accounts-behind').text()).toContain('What you see may be out of date.')
    api.on('GET', '/accounts', ok({ data: [data.account({ id: ids.bank, name: 'Pay' })], meta: { next_cursor: null, totals: data.totals() } }))
    await click(view, 'accounts-behind-retry')
    expect(view.find('accounts-behind').exists()).toBe(false)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('takes everything away when the role lost it', async () => {
    const api = new AccountsApi()
    const view = await open(path, api)
    api.on('GET', '/accounts', fail(403, 'forbidden'))
    await useAccounts().refresh()
    await settle()
    expect(view.find('accounts').exists()).toBe(false)
    expect(view.find('error-state').exists()).toBe(true)
  })

  it('is asked for again after a balance moved, when somebody has it', async () => {
    const api = new AccountsApi()
    const view = await open('/en/app/settings/profile', api)
    const accounts = useAccounts()
    await accounts.balancesChanged()
    expect(api.calls('GET', '/accounts')).toHaveLength(0)
    await useRouter().push(path)
    await settle()
    api.accounts = api.accounts.map((item) => (item.id === ids.cash ? { ...item, current_balance: data.egp(100) } : item))
    await accounts.balancesChanged()
    await settle()
    expect(words(row(view, ids.cash))).toContain('EGP 1')
  })

  /** Holds the answer of a route back until it is released. */
  const hold = (matches: (url: string, method: string) => boolean) => {
    const answer = globalThis.fetch
    const waiting: (() => void)[] = []
    vi.stubGlobal('fetch', async (url: string, init: RequestInit = {}) => {
      const response = await answer(url, init)
      if (matches(String(url), init.method ?? 'GET')) await new Promise<void>((resolve) => waiting.push(resolve))
      return response
    })
    return async () => {
      waiting.splice(0).forEach((release) => release())
      await settle()
    }
  }

  it('is emptied when another workspace opens, also of an answer that comes late', async () => {
    const api = new AccountsApi()
    const view = await open(path, api)
    const release = hold((url, method) => url.includes('/accounts') && method === 'POST')
    const accounts = useAccounts()
    const adding = accounts.create({ type: 'cash', name: 'Late one', currency: 'USD', visibility: 'workspace', opening_balance: { amount: 0, currency: 'USD' } })
    await settle()
    api.accounts = [data.account({ id: ids.unknown, name: 'Till' })]
    await useWorkspaces().open(shell.ids.shop)
    await settle()
    expect(accounts.find(ids.bank)).toBeNull()
    await useRouter().push(path)
    await settle()
    await release()
    await adding
    expect(shown(view)).toEqual([ids.unknown])
    expect(accounts.switchedOn.value).toEqual([])
    expect(api.calls('GET', '/accounts').at(-1)?.headers['x-workspace-id']).toBe(shell.ids.shop)
  })

  it('shows nothing of one user to the next in the same workspace', async () => {
    const api = new AccountsApi()
    await open(path, api)
    const accounts = useAccounts()
    const here = accounts.here()
    const release = hold((url, method) => url.includes('/accounts') && method === 'PATCH')
    const hiding = accounts.update(ids.bank, { visibility: 'private' })
    await settle()
    const session = useSession()
    api.on('POST', '/auth/logout', noContent())
    api.on('POST', '/auth/login', ok({ data: { two_factor_required: false, challenge: null, user: shell.user, token: null, device: null } }))
    await session.login({ email: 'a@example.com', password: 'x' })
    useWorkspaces().currentId.value = shell.ids.personal
    accounts.list.value = []
    await release()
    await hiding
    expect(accounts.list.value).toEqual([])
    expect(here()).toBe(false)
  })
})

describe('the widget', () => {
  const home = async (api: AccountsApi) => {
    const view = await open('/en/app', api)
    await vi.waitFor(() => expect(view.wrapper.find('[data-widget="account_balances"]').text()).not.toBe(''))
    await settle()
    return view
  }

  it('shows the total and leads to the accounts', async () => {
    const api = new AccountsApi()
    api.totals = data.totals({ missing_currencies: ['SDG'] })
    const view = await home(api)
    expect(words(view.get('account-balances'))).toBe('Account balances about EGP 140,946.25 Without SDG')
    expect(view.get('account-balances').attributes('href')).toBe(path)
  })

  it.each([
    ['there are no accounts', new AccountsApi(data.allKeys, []), 'No accounts yet Add account'],
    ['more is owed', only({ type: 'credit_card', amount: -5_000 }), 'You owe more than you have EGP 50'],
    ['nothing could be converted', only({ currency: 'SDG', amount: 5_000 }), 'Account balances No total: no exchange rate for SDG'],
  ])('says it when %s', async (_name, api, text) => {
    const view = await home(api)
    expect(words(view.get('account-balances'))).toBe(text)
  })

  it('has its error state', async () => {
    const api = new AccountsApi().on('GET', '/accounts', fail(500, 'server_error'))
    const view = await home(api)
    expect(view.find('error-state').exists()).toBe(true)
  })
})
