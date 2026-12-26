import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { AccountPicker } from '#components'
import { useAccounts } from '#imports'
import { registerWidgets } from '~/utils/registries'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as data from './fixtures/accounts'
import { AccountsApi } from './support/accounts-api'

// <AccountPicker> as another layer uses it: in a form of its own, here inside a dashboard widget.
isolateTests()

const { ids } = data
const account = ref<string | null>(null)
const exclude = ref<string | null>(null)
const required = ref(false)
const sent = vi.fn()

beforeEach(() => {
  account.value = null
  exclude.value = null
  required.value = false
  sent.mockReset()
})
afterEach(() => void vi.useRealTimers())

const Form = defineComponent({
  setup: () => () =>
    h('form', { onSubmit: (event: Event) => (event.preventDefault(), sent()) }, [
      h(AccountPicker, { modelValue: account.value, 'onUpdate:modelValue': (id: string | null) => (account.value = id), exclude: exclude.value, required: required.value, label: 'From', hint: 'Where it came from' }),
    ]),
})

async function openForm(api = new AccountsApi(), prefix = '/en') {
  registerWidgets({ fx_form: Form })
  api.capabilities[shell.ids.personal] = { ...api.capabilities[shell.ids.personal]!, widgets: [{ key: 'fx_form', size: 'lg' }] }
  const view = await open(`${prefix}/app`, api)
  await vi.waitFor(() => expect(view.find('account-picker').exists()).toBe(true))
  await settle()
  const input = () => view.get('account-picker')
  const list = () => view.get('account-options')
  const options = () => list().findAll('[role="option"]')
  const act = async (action: Promise<unknown>) => {
    await action
    await settle()
  }
  return {
    view,
    api,
    input,
    list,
    options,
    isOpen: () => input().attributes('aria-expanded') === 'true',
    value: () => (input().element as HTMLInputElement).value,
    keys: () => options().map((item) => item.attributes('data-option')),
    marked: () => options().find((item) => item.attributes('id') === input().attributes('aria-activedescendant'))?.attributes('data-option'),
    click: () => act(input().trigger('click')),
    type: (text: string) => act(input().setValue(text)),
    press: (key: string) => act(input().trigger('keydown', { key })),
    pick: (key: string) => act(list().get(`[data-option="${key}"]`).trigger('click')),
    leave: () => act(input().trigger('blur')),
  }
}

describe('AccountPicker', () => {
  it('lists the accounts in use in their groups, with their balances and the lock of a private one', async () => {
    const picker = await openForm()
    await picker.click()
    expect(picker.keys()).toEqual([ids.cash, ids.bank, ids.savings, ids.dollars, ids.wallet, ids.card])
    expect(picker.list().findAll('[role="group"]').map((group) => document.getElementById(group.attributes('aria-labelledby')!)?.textContent)).toEqual(['Cash and bank', 'Mobile wallets', 'Credit cards'])
    expect(picker.input().attributes('aria-controls')).toBe(picker.list().get('[role="listbox"]').attributes('id'))
    const [, bank, savings, dollars, , card] = picker.options()
    expect(bank!.text()).toContain('ends in 4821')
    expect(savings!.text()).toContain('Private')
    expect(dollars!.text()).toContain('1,200')
    expect(card!.text()).toContain('You owe')
  })

  it('chooses with the arrows and Enter, shows the balance under the field and does not send the form', async () => {
    const picker = await openForm()
    await picker.press('ArrowDown')
    await picker.press('ArrowDown')
    await picker.press('ArrowDown')
    expect(picker.marked()).toBe(ids.bank)
    await picker.press('Enter')
    expect(account.value).toBe(ids.bank)
    expect(picker.isOpen()).toBe(false)
    expect(picker.value()).toBe('Salary')
    expect(picker.view.get('account-picker-balance').text()).toContain('18,450.50')
    const described = picker.input().attributes('aria-describedby')!.split(' ').map((id) => document.getElementById(id)?.textContent)
    expect(described[0]).toBe('Where it came from')
    expect(described[1]).toContain('18,450.50')
    expect(sent).not.toHaveBeenCalled()
  })

  it('finds by name, bank, last digits, currency and type, an exact name first', async () => {
    const api = new AccountsApi(data.allKeys, [data.account({ name: 'CIB salary', sort: 1 }), data.account({ id: ids.wallet, type: 'wallet', name: 'محفظة أحمد', sort: 2 }), data.account({ id: ids.card, type: 'credit_card', name: 'CIB', last_four: '0077', sort: 3 })])
    const picker = await openForm(api)
    await picker.type('cib')
    expect(picker.keys()).toEqual([ids.cash, ids.card])
    expect(picker.marked()).toBe(ids.card)
    for (const [text, key] of [['٠٠٧٧', ids.card], ['credit', ids.card], ['احمد', ids.wallet]] as const) {
      await picker.type(text)
      expect(picker.keys()).toEqual([key])
    }
    await picker.type('nothing')
    expect(picker.list().text()).toContain('No account matches "nothing".')
    await picker.press('Escape')
    await picker.leave()
    expect(picker.value()).toBe('')
  })

  it('does not offer the other side of a transfer', async () => {
    exclude.value = ids.bank
    const picker = await openForm()
    await picker.click()
    expect(picker.keys()).not.toContain(ids.bank)
    expect(picker.keys()).toHaveLength(5)
  })

  it('leaves archived accounts out, but keeps the one the record has already', async () => {
    account.value = ids.oldBank
    const picker = await openForm()
    expect(picker.value()).toBe('Old bank')
    await picker.click()
    expect(picker.keys()).toContain(ids.oldBank)
    expect(picker.keys()).not.toContain(ids.oldCard)
    expect(picker.list().get(`[data-option="${ids.oldBank}"]`).text()).toContain('In the archive')
    await picker.pick(ids.cash)
    await picker.click()
    expect(picker.keys()).toContain(ids.oldBank)
  })

  it('is cleared by its button and by emptying it, unless it is required', async () => {
    account.value = ids.cash
    const picker = await openForm()
    await picker.view.get('account-clear').trigger('click')
    expect(account.value).toBeNull()
    expect(document.activeElement).toBe(picker.input().element)
    account.value = ids.cash
    required.value = true
    await settle()
    expect(picker.view.find('account-clear').exists()).toBe(false)
    await picker.type('')
    await picker.leave()
    expect(account.value).toBe(ids.cash)
  })

  it('asks once more for an account it does not know', async () => {
    const api = new AccountsApi()
    const picker = await openForm(api)
    api.accounts = [...api.accounts, data.account({ id: ids.unknown, name: 'New one', sort: 20 })]
    account.value = ids.unknown
    await settle()
    expect(picker.value()).toBe('New one')
    account.value = '01jnone0000000000000000000'
    await settle()
    expect(picker.value()).toBe('An account you cannot see')
    // Two calls each: the accounts in use and the archive.
    expect(api.calls('GET', '/accounts')).toHaveLength(6)
  })

  it('shows a balance that moved behind the open list, and leaves the mark where it is', async () => {
    const api = new AccountsApi()
    const picker = await openForm(api)
    await picker.click()
    await picker.press('ArrowDown')
    await picker.press('ArrowDown')
    expect(picker.marked()).toBe(ids.bank)
    api.accounts = [data.account({ id: ids.unknown, name: 'First', sort: 0 }), ...api.accounts.map((item) => (item.id === ids.bank ? { ...item, current_balance: data.egp(700) } : item))]
    await useAccounts().balancesChanged()
    await settle()
    expect(picker.keys()[0]).toBe(ids.unknown)
    expect(picker.marked()).toBe(ids.bank)
    expect(picker.options()[2]!.text()).toMatch(/EGP\s*7$/)
  })

  it('has its error and empty states in the list', async () => {
    const api = new AccountsApi().on('GET', '/accounts', fail(500, 'server_error'))
    const picker = await openForm(api)
    await picker.click()
    expect(picker.list().find('[data-testid="error-state"]').exists()).toBe(true)
    api.on('GET', '/accounts', { status: 200, body: { data: [], meta: { next_cursor: null, totals: data.totals() } } })
    await picker.list().get('button').trigger('click')
    await settle()
    expect(picker.list().text()).toContain('There are no accounts to choose from.')
  })

  it('is off, with the reason, without `accounts.view`', async () => {
    const picker = await openForm(new AccountsApi([]))
    expect(picker.input().attributes('disabled')).toBeDefined()
    expect(picker.view.wrapper.text()).toContain('Your role in this workspace does not include accounts.')
    expect(picker.api.calls('GET', '/accounts')).toHaveLength(0)
  })

  it('speaks Arabic', async () => {
    const picker = await openForm(new AccountsApi(), '')
    await picker.click()
    expect(picker.input().attributes('placeholder')).toBe('اختر حسابًا')
    expect(picker.options()[5]!.text()).toContain('عليك')
  })
})
