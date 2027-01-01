import type { Card, CardReward, CardRewardInput, CardSettingsInput, CardStatement, CardSuggestion, CardSuggestionInput } from '#layers/credit_cards/app/types/cards'
import * as shell from '../../../../tests/fixtures/data'
import { fail, noContent, ok, type FakeRequest, type FakeResponse } from '../../../../tests/support/fake-api'
import { scheduledKeys } from '../../../scheduled/tests/fixtures/scheduled'
import { ScheduledApi } from '../../../scheduled/tests/support/scheduled-api'
import { everyKey as otherKeys } from '../../../transactions/tests/support/transactions-api'
import * as data from '../fixtures/cards'

export const everyKey = [...otherKeys, ...scheduledKeys, ...data.cardKeys]

/** The routes of /packages/contracts/openapi/credit_cards.yaml over lists in memory: enough of the rules for the screens. */
export class CardsApi extends ScheduledApi {
  cards: Card[] = [data.gold]
  statements: CardStatement[] = data.statements
  suggestions: CardSuggestion[] = []
  rewards: CardReward[] = []
  private readonly once = new Map<string, FakeResponse>()
  private ownIds = 900

  constructor(keys: string[] = everyKey) {
    super(keys)
    this.items = [...this.items, ...data.instalments]
    if (keys.includes('credit_cards.view')) {
      for (const workspace of [shell.ids.personal, shell.ids.shop]) {
        const before = this.capabilities[workspace]!
        this.capabilities[workspace] = { ...before, nav: [...before.nav, { key: 'cards', route: '/app/cards', icon: 'credit-card' }], widgets: [...before.widgets, { key: 'card_due', size: 'sm' }] }
      }
    }
    const page = <T>(all: T[], { query }: FakeRequest) => {
      const at = Number(query.get('cursor') ?? 0)
      const limit = Number(query.get('limit') ?? 25)
      return ok({ data: all.slice(at, at + limit), meta: { next_cursor: at + limit < all.length ? String(at + limit) : null } })
    }
    const one = (answer: (found: Card, request: FakeRequest, params: string[]) => FakeResponse) => (request: FakeRequest, params: string[]) => {
      const found = this.cards.find((card) => card.account.id === params[0])
      return found ? answer(found, request, params) : fail(404, 'not_found')
    }

    this.on('GET', '/cards', () => ok({ data: this.cards.filter((card) => !card.account.is_archived) }))
    this.on('GET', '/accounts/*/card', one((found) => ok({ data: found })))
    this.on('PUT', '/accounts/*/card', one((found, { body }) => {
      const settings = body as unknown as CardSettingsInput
      const available = { ...settings.limit, amount: settings.limit.amount - found.used.amount - found.kept.amount }
      return ok({ data: this.putCard({ ...found, settings, available, open_period: found.open_period ?? data.gold.open_period }) })
    }))
    this.on('GET', '/accounts/*/statements', one((found, request) => page(found.settings ? this.statements : [], request)))
    this.on('GET', '/accounts/*/card/suggestions', one(() => ok({ data: this.suggestions })))
    this.on('POST', '/accounts/*/card/suggestions', one((_found, { body, headers }) => {
      const key = headers['idempotency-key']
      if (!key) return fail(400, 'no_key')
      if (this.once.has(key)) return this.once.get(key)!
      const input = body as unknown as CardSuggestionInput
      const wanted = this.suggestions.find((item) => item.kind === input.kind && item.statement_id === (input.statement_id ?? null))
      if (!wanted) return fail(409, 'suggestion_gone')
      this.suggestions = this.suggestions.filter((item) => item !== wanted)
      const answer = { status: 201, body: { data: { transaction_id: data.ids.recorded, status: this.needsApproval ? 'pending' : 'posted' } } }
      this.once.set(key, answer)
      return answer
    }))
    this.on('GET', '/accounts/*/rewards', one((_found, request) => page(this.rewards, request)))
    this.on('POST', '/accounts/*/rewards', one((_found, { body, headers }) => {
      const key = headers['idempotency-key']
      if (!key) return fail(400, 'no_key')
      if (this.once.has(key)) return this.once.get(key)!
      const made: CardReward = { id: `01jnew${String(++this.ownIds).padStart(20, '0')}`, ...(body as unknown as CardRewardInput) }
      this.rewards = [made, ...this.rewards]
      const answer = { status: 201, body: { data: made } }
      this.once.set(key, answer)
      return answer
    }))
    this.on('DELETE', '/accounts/*/rewards/*', one((_found, _request, [, reward]) => {
      if (!this.rewards.some((item) => item.id === reward)) return fail(404, 'not_found')
      this.rewards = this.rewards.filter((item) => item.id !== reward)
      return noContent()
    }))

    this.on('GET', '/dashboard', ({ query }) => {
      const due = this.cards.filter((card) => card.to_pay)
      return ok({ widgets: query.get('keys')!.split(',').map((key) => ({ key, data: key === 'card_due' ? { cards: due.slice(0, 3), count: due.length } : null })) })
    })
  }

  putCard(now: Card): Card {
    this.cards = this.cards.map((card) => (card.account.id === now.account.id ? now : card))
    return now
  }

  /** A second card, so that there is a list. */
  withSilver(): this {
    this.cards = [...this.cards, data.silver]
    this.accounts = [...this.accounts, data.silverAccount]
    return this
  }
}

/** Somebody who may only look: the API says so in `can`. */
export function viewer(changes: Partial<Card> = {}): CardsApi {
  const api = new CardsApi(everyKey.filter((key) => key.endsWith('.view')))
  api.cards = [{ ...data.gold, ...changes, can: { update: false, pay: false, buy: false, record_fee: false } }]
  return api
}
