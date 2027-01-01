import { ok, type FakeApi } from '../../../../tests/support/fake-api'
import { CLAUDE_TEXT_VERSION } from '../../app/composables/useClaude'
import type { AiConsent } from '../../app/types/ai'

/** Claude's side of the fake API: the agreement of the user, as packages/contracts/openapi/ai.yaml has it. */
export function withClaude(api: FakeApi, start: Partial<AiConsent> = {}): { consent: AiConsent } {
  const state = { consent: { is_available: true, is_paused: false, has_agreed: false, agreed_before: false, agreed_at: null, version: CLAUDE_TEXT_VERSION, ...start } as AiConsent }
  api.on('GET', '/me/ai', () => ok({ data: state.consent }))
  api.on('PUT', '/me/ai/consent', () => ok({ data: (state.consent = { ...state.consent, has_agreed: true, agreed_before: false, agreed_at: '2026-12-31T12:00:00Z' }) }))
  api.on('DELETE', '/me/ai/consent', () => ok({ data: (state.consent = { ...state.consent, has_agreed: false, agreed_before: false, agreed_at: null }) }))
  return state
}
