import { FakeApi, ok, type FakeRequest } from '../../../../tests/support/fake-api'
import { personal } from '../../../../tests/fixtures/data'
import { withClaude } from '../../../ai/tests/support/claude-api'
import type { AiConsent } from '../../../ai/app/types/ai'
import type { OnboardingAnswers } from '../../app/types/onboarding'

const money = (amount: number, currency = 'EGP') => ({ amount, currency })

/** What Claude makes of "I'm a freelance designer. 1,500 cash, 24,000 in CIB, 600 dollars". */
export const readAnswers: OnboardingAnswers = {
  purpose: 'freelance',
  name: null,
  currency: 'EGP',
  accounts: [
    { type: 'cash', name: 'Cash', currency: 'EGP', balance: money(150_000) },
    { type: 'bank', name: 'CIB', currency: 'EGP', balance: money(2_400_000) },
    { type: 'bank', name: 'Dollars', currency: 'USD', balance: money(60_000, 'USD') },
  ],
}

const currencyNames = { AED: 'UAE dirham', EGP: 'Egyptian pound', EUR: 'Euro', GBP: 'British pound', KWD: 'Kuwaiti dinar', SAR: 'Saudi riyal', USD: 'US dollar' }

/** The API for somebody without a workspace, as packages/contracts/openapi/onboarding.yaml has it. */
export function newcomerApi(consent: Partial<AiConsent> = {}): FakeApi {
  const api = new FakeApi()
  api.workspaces = []
  withClaude(api, consent)
  api.on('GET', '/currencies', () => ok({ data: Object.entries(currencyNames).map(([code, name]) => ({ code, name, minor_unit: code === 'KWD' ? 3 : 2 })) }))
  api.on('POST', '/onboarding/interpret', () => ok({ data: readAnswers }))
  api.on('POST', '/onboarding/complete', ({ body }: FakeRequest) => {
    const workspace = { ...personal, base_currency: String(body?.currency) }
    api.workspaces = [workspace]
    return { status: 201, body: { data: workspace, meta: { modules_enabled: [] } } }
  })
  return api
}
