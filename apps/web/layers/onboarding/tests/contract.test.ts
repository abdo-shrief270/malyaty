import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import { readAnswers } from './support/onboarding-api'

describe('what the tests use follows the contract', () => {
  it('OnboardingAnswers', () => {
    expect(errorsOf('OnboardingAnswers', readAnswers)).toEqual([])
    expect(errorsOf('AiConsent', { is_available: true, is_paused: false, has_agreed: false, agreed_before: false, agreed_at: null, version: 2 })).toEqual([])
  })
})
