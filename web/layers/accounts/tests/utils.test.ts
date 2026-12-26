import { describe, expect, it } from 'vitest'
import { balanceState, groupAccounts, holdsAccountNumber, orderAccounts, readLastFour, shownBalance } from '../app/utils/accounts'
import * as data from './fixtures/accounts'

describe('accounts', () => {
  it('are in their order, the older first where two have the same place', () => {
    const [a, b, c] = data.accounts as [(typeof data.accounts)[0], (typeof data.accounts)[0], (typeof data.accounts)[0]]
    expect(orderAccounts([{ ...c, sort: 2 }, b, a]).map((item) => item.id)).toEqual([a.id, b.id, c.id])
  })

  it('are grouped, without empty groups', () => {
    const active = data.accounts.filter((item) => !item.is_archived)
    expect(groupAccounts(active).map(({ key, accounts }) => [key, accounts.length])).toEqual([['money', 4], ['wallets', 1], ['cards', 1]])
    expect(groupAccounts([data.custody]).map(({ key }) => key)).toEqual(['custody'])
  })

  it('say what is owed instead of a minus, on a card only', () => {
    expect([balanceState('credit_card', -5), shownBalance('credit_card', -5)]).toEqual(['owed', 5])
    expect([balanceState('credit_card', 0), balanceState('credit_card', 5)]).toEqual(['settled', 'ahead'])
    expect([balanceState('bank', -5), shownBalance('bank', -5), balanceState('cash', 0)]).toEqual(['below', -5, 'plain'])
    expect(shownBalance('credit_card', -Number.MAX_SAFE_INTEGER)).toBe(Number.MAX_SAFE_INTEGER)
  })
})

describe('numbers of accounts and cards', () => {
  it.each([['4821', '4821'], [' ٤٨٢١ ', '4821'], ['۴۸ ۲۱', '4821'], ['0077', '0077'], ['482', null], ['48210', null], ['48a1', null], ['', null]])('reads %s as the last four', (typed, read) => {
    expect(readLastFour(typed)).toBe(read)
  })

  it('knows a whole number in a text', () => {
    expect(holdsAccountNumber('CIB 5078 0312 4821 0077')).toBe(true)
    expect(holdsAccountNumber('بنك ١٢٣٤٥٦٧٨')).toBe(true)
    expect(holdsAccountNumber('Bank 1898, branch 12')).toBe(false)
  })
})
