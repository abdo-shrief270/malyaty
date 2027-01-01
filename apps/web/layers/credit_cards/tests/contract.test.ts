import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import { cardFieldsOf, cardSettingsInput } from '../app/utils/card-settings'
import * as data from './fixtures/cards'
import { CardsApi } from './support/cards-api'

// The fixtures of this layer's tests, and what its forms send, follow /packages/contracts/openapi/credit_cards.yaml.
const headers = { 'x-workspace-id': '01jtest0000000000000000010', 'idempotency-key': 'one' }
const answer = (method: string, path: string, body?: object): { data: unknown } => new CardsApi().handle(method, `/api/v1${path}`, headers, body ? JSON.stringify(body) : null).body as { data: unknown }
const input = cardSettingsInput(cardFieldsOf(data.settings({ reward_type: 'cashback', reward_rate: '1.5' })), 'EGP')

describe('what the tests use follows the contract', () => {
  it.each<[string, unknown[]]>([
    ['Card', [data.gold, data.silver, data.card(data.bare), answer('PUT', `/accounts/${data.ids.gold}/card`, input).data]],
    ['CardSettings', [data.settings()]],
    ['CardSettingsInput', [input]],
    ['CardStatement', data.statements],
    ['CardSuggestion', data.suggestions],
    ['CardReward', [...data.rewards, answer('POST', `/accounts/${data.ids.gold}/rewards`, { kind: 'points', value: 5, earned_on: data.today, note: null }).data]],
    ['CardDueWidget', [(answer('GET', '/dashboard?keys=card_due') as unknown as { widgets: { data: unknown }[] }).widgets[0]!.data]],
    ['ScheduledItem', data.instalments],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
