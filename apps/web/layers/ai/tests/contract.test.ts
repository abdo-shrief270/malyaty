import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import { december, quiet } from './fixtures/admin-ai'

describe('the fixtures of Claude follow the contract', () => {
  it.each<[string, unknown]>([
    ['AdminAi', december],
    ['AdminAi', quiet],
    ['AiConsent', { is_available: true, is_paused: true, has_agreed: false, agreed_before: true, agreed_at: null, version: 2 }],
  ])('%s', (schema, value) => expect(errorsOf(schema, value)).toEqual([]))
})
