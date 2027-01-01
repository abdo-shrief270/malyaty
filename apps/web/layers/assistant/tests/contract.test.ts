import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/assistant'
import { AssistantApi } from './support/assistant-api'

// The fixtures of this layer's tests follow /packages/contracts/openapi/assistant.yaml.
const headers = { 'x-workspace-id': '01jtest0000000000000000010', 'idempotency-key': 'one' }
const answer = (api: AssistantApi, method: string, path: string, body?: object) => (api.handle(method, `/api/v1${path}`, headers, body ? JSON.stringify(body) : null).body as { data: { id: string } }).data

describe('what the tests use follows the contract', () => {
  it('chats, before and after the answer', () => {
    const api = new AssistantApi()
    for (const text of ['I paid 500', 'photo', 'How much for food?', 'Remove the taxi', 'make it 600', 'email it', 'fail']) {
      const thinking = answer(api, 'POST', '/assistant/conversations', { text })
      expect(errorsOf('AssistantConversation', thinking)).toEqual([])
      expect(errorsOf('AssistantConversation', answer(api, 'GET', `/assistant/conversations/${thinking.id}`))).toEqual([])
    }
    for (const method of ['GET', 'POST', 'GET', 'GET']) expect(errorsOf('AssistantInsight', answer(api, method, '/assistant/insights', method === 'POST' ? { month: '2026-12' } : undefined))).toEqual([])
    expect(errorsOf('AssistantAction', answer(api, 'POST', `/assistant/actions/${data.ids.expense}/confirm`, { revision: 1 }))).toEqual([])
    expect(errorsOf('AssistantAction', answer(api, 'POST', `/assistant/actions/${data.ids.removal}/dismiss`))).toEqual([])
  })
})
