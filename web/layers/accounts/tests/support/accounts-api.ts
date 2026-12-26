import type { Account, AccountTotals } from '#layers/accounts/app/types/accounts'
import * as shell from '../../../../tests/fixtures/data'
import { fail, noContent, ok, type FakeHandler } from '../../../../tests/support/fake-api'
import { CurrencyApi } from '../../../currency/tests/support/currency-api'
import * as data from '../fixtures/accounts'

const RATES: Record<string, number> = { EGP: 1, USD: 54.23, KWD: 17.66 }

/**
 * The routes of /contracts/openapi/accounts.yaml over a list in memory, with the rules the screens show: totals of what
 * the filter matches, a balance that follows its opening balance, a module that a foreign currency switches on. It
 * refuses only where a test asks for that.
 */
export class AccountsApi extends CurrencyApi {
  accounts: Account[]
  /** Instead of the sums, for a test about their words. */
  totals: AccountTotals | null = null
  /** Rows on a page; the API itself has up to 100. */
  pageSize = 100
  /** `multi_currency` is on: an account in another currency switches nothing on. */
  hasCurrencies = false
  used = new Set<string>()
  private added = 100

  constructor(keys: string[] = data.allKeys, accounts: Account[] = data.accounts) {
    super()
    this.accounts = accounts
    for (const workspace of [shell.ids.personal, shell.ids.shop]) {
      const before = this.capabilities[workspace]!
      this.capabilities[workspace] = {
        ...before,
        permissions: [...before.permissions, ...keys],
        nav: keys.includes('accounts.view') ? [{ key: 'accounts', route: '/app/accounts', icon: 'wallet' }] : [],
        widgets: keys.includes('accounts.view') ? [{ key: 'account_balances', size: 'sm' }] : [],
        quick_actions: [],
      }
    }
    const one = (answer: (account: Account, body: Record<string, unknown>) => Partial<Account>): FakeHandler => ({ body }, [id]) => {
      const found = this.accounts.find((item) => item.id === id)
      if (!found) return fail(404, 'not_found', {}, 'This was not found.')
      const next = { ...found, ...answer(found, body ?? {}) }
      this.accounts = this.accounts.map((item) => (item.id === id ? next : item))
      return ok({ data: next })
    }

    this.on('GET', '/accounts', ({ query }) => {
      const archived = query.get('filter[is_archived]')
      const all = this.accounts.filter((item) => archived === null || String(item.is_archived) === archived).sort((a, b) => a.sort - b.sort)
      const from = Number(query.get('cursor') ?? 0)
      const until = from + Math.min(this.pageSize, Number(query.get('limit') ?? 25))
      return ok({ data: all.slice(from, until), meta: { next_cursor: until < all.length ? String(until) : null, totals: this.totals ?? this.sums(all) } })
    })
    this.on('POST', '/accounts', ({ body }) => {
      const input = body as Partial<Account> & { holder_user_id?: string }
      const { holder_user_id: holder, ...rest } = input
      this.added += 1
      const created = data.account({
        ...rest,
        id: `01jnew${String(this.added).padStart(20, '0')}`,
        opening_on: input.opening_on ?? '2026-12-22',
        current_balance: input.opening_balance,
        owner_user_id: input.visibility === 'private' ? shell.ids.user : null,
        holder: holder ? { id: holder, name: 'Sara Nabil' } : null,
        sort: this.added,
      })
      this.accounts = [...this.accounts, created]
      const enabled = created.currency !== 'EGP' && created.visibility === 'workspace' && !this.hasCurrencies
      this.hasCurrencies ||= enabled
      return { status: 201, body: { data: created, meta: { modules_enabled: enabled ? ['multi_currency'] : [] } } }
    })
    this.on('PATCH', '/accounts/*', one((found, body) => {
      const changes = body as Partial<Account>
      const opening = changes.opening_balance ?? found.opening_balance
      return {
        ...changes,
        current_balance: { amount: found.current_balance.amount + opening.amount - found.opening_balance.amount, currency: opening.currency },
        owner_user_id: (changes.visibility ?? found.visibility) === 'private' ? shell.ids.user : null,
      }
    }))
    this.on('POST', '/accounts/*/archive', one(() => ({ is_archived: true })))
    this.on('DELETE', '/accounts/*', (_request, [id]) => {
      if (this.used.has(id!)) return fail(409, 'account_in_use')
      this.accounts = this.accounts.filter((item) => item.id !== id)
      return noContent()
    })
    this.on('PATCH', '/modules/*', ({ body }, [key]) => {
      if (key === 'multi_currency') this.hasCurrencies = body?.enabled === true
      return ok({ data: shell.modules, meta: { changed: [key] } })
    })
  }

  private sums(accounts: Account[]): AccountTotals {
    const known = accounts.filter((item) => RATES[item.currency])
    const worth = known.map((item) => Math.round(item.current_balance.amount * RATES[item.currency]!))
    const sum = (values: number[]) => data.egp(values.reduce((total, value) => total + value, 0))
    const foreign = known.some((item) => item.currency !== 'EGP')
    return {
      assets: sum(worth.filter((value) => value > 0)),
      debts: sum(worth.filter((value) => value < 0)),
      net: sum(worth),
      is_converted: foreign,
      rates_on: foreign ? '2026-12-22' : null,
      missing_currencies: [...new Set(accounts.filter((item) => !RATES[item.currency]).map((item) => item.currency))],
    }
  }
}

/** A member who may only look: the API answers `can` with nothing. */
export const viewer = (): AccountsApi => new AccountsApi(['accounts.view'], data.accounts.map((item) => ({ ...item, can: data.nothing })))

/** The company opens first, and has a custody. */
export function company(keys: string[] = data.allKeys): AccountsApi {
  const api = new AccountsApi(keys, [...data.accounts, data.custody])
  api.workspaces = [shell.shop, shell.personal]
  return api
}
