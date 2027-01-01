import { describe, expect, it, vi } from 'vitest'
import { FakeApi, fail, ok } from '../../../tests/support/fake-api'
import { personal } from '../../../tests/fixtures/data'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import { newcomerApi, readAnswers } from './support/onboarding-api'

isolateTests()

type View = Awaited<ReturnType<typeof open>>
async function tap(view: View, ...testIds: string[]): Promise<void> {
  for (const id of testIds) {
    await view.get(id).trigger('click')
    await settle()
  }
}
async function submit(view: View): Promise<void> {
  await view.wrapper.get('form').trigger('submit')
  await settle()
}
async function type(view: View, text: string): Promise<void> {
  await view.get('claude-text').setValue(text)
  await view.get('claude-box').trigger('submit')
  await settle()
}
const step = (view: View) => view.get('welcome').attributes('data-step')
const sent = (api: FakeApi) => api.calls('POST', '/onboarding/complete')[0]!

describe('the first questions, with taps', () => {
  it('leads a newcomer here and makes everything at the end', async () => {
    const api = newcomerApi({ is_available: false })
    const view = await open('/en/app', api)
    expect(view.path()).toBe('/en/app/welcome')
    expect(view.get('progress').text()).toBe('1 of 5')
    // No key on the server: no box that would not work.
    expect(view.find('claude-box').exists()).toBe(false)

    await tap(view, 'purpose-personal')
    expect(step(view)).toBe('accounts')
    await tap(view, 'account-foreign', 'account-credit_card', 'account-cash', 'account-bank', 'account-bank', 'next')
    expect(step(view)).toBe('currency')
    await tap(view, 'currency-EGP')
    expect(step(view)).toBe('balances')

    const amounts = view.wrapper.findAll('[data-testid="money-input"]')
    expect(amounts).toHaveLength(3)
    await amounts[0]!.setValue('1,500')
    await amounts[1]!.setValue('2000')
    await submit(view)
    expect(step(view)).toBe('review')
    expect(view.get('review').text()).toContain('Other currencies')
    expect(api.requests.filter((request) => request.method === 'POST')).toHaveLength(0)

    await tap(view, 'start')
    expect(sent(api).body).toEqual({
      purpose: 'personal',
      name: null,
      currency: 'EGP',
      accounts: [
        { type: 'cash', name: 'Cash', currency: 'EGP', balance: { amount: 150_000, currency: 'EGP' } },
        { type: 'credit_card', name: 'Credit card', currency: 'EGP', balance: { amount: -200_000, currency: 'EGP' } },
        { type: 'bank', name: 'US dollar account', currency: 'USD' },
      ],
      was_typed: false,
    })
    expect(sent(api).headers['idempotency-key']).toBeTruthy()
    await vi.waitFor(() => expect(view.path()).toBe('/en/app'))
  })

  it('asks a company for its name, and nobody else', async () => {
    const view = await open('/app/welcome', newcomerApi())
    await tap(view, 'purpose-business')
    expect(step(view)).toBe('name')
    expect(view.get('progress').text()).toBe('2 من 6')
    await submit(view)
    expect(step(view)).toBe('name')
    await view.wrapper.get('input[name="organization"]').setValue('Delta')
    await submit(view)
    expect(step(view)).toBe('accounts')
  })

  it('can start with nothing in it, and goes back a question', async () => {
    const api = newcomerApi()
    const view = await open('/en/app/welcome', api)
    await tap(view, 'purpose-freelance', 'next', 'currency-SAR')
    expect(step(view)).toBe('review')
    await tap(view, 'back')
    expect(step(view)).toBe('currency')
    await tap(view, 'currency-KWD', 'start')
    expect(sent(api).body).toMatchObject({ purpose: 'freelance', currency: 'KWD', accounts: [] })
  })

  it('changes one answer from the review and comes back to it', async () => {
    const view = await open('/en/app/welcome', newcomerApi())
    await tap(view, 'purpose-personal', 'account-cash', 'next', 'currency-EGP')
    await view.get('money-input').setValue('1500')
    await submit(view)
    await tap(view, 'change', 'change-currency', 'currency-KWD')
    expect(step(view)).toBe('review')
    // The number stays the number, in a currency with three decimals.
    expect(view.wrapper.get('[data-testid^="review-account"]').text().replace(/\s/g, '')).toBe('CashKWD1,500')
  })

  it('asks again for an amount that does not fit the decimals of the new currency', async () => {
    const view = await open('/en/app/welcome', newcomerApi())
    await tap(view, 'purpose-personal', 'account-cash', 'account-bank', 'next', 'currency-KWD')
    const amounts = view.wrapper.findAll('[data-testid="money-input"]')
    await amounts[0]!.setValue('1.505')
    await amounts[1]!.setValue('20')
    await submit(view)
    expect(step(view)).toBe('review')
    await tap(view, 'change', 'change-currency', 'currency-EGP')
    expect(step(view)).toBe('balances')
    expect(view.wrapper.findAll<HTMLInputElement>('[data-testid="money-input"]').map((field) => field.element.value)).toEqual(['', '20'])
    // Left empty it is an answer.
    await submit(view)
    expect(step(view)).toBe('review')
  })

  it('asks again for an amount that was left unreadable', async () => {
    const view = await open('/en/app/welcome', newcomerApi())
    await tap(view, 'purpose-personal', 'account-cash', 'next', 'currency-EGP')
    await view.get('money-input').setValue('1500')
    await submit(view)
    await view.wrapper.get('[data-testid="change"]').trigger('click')
    await view.wrapper.get('[data-testid^="change-account-"]').trigger('click')
    await settle()
    await view.get('money-input').setValue('15.005')
    await tap(view, 'back', 'currency-EGP')
    expect(step(view)).toBe('balances')
  })

  it('does not open a question before the ones it needs', async () => {
    const view = await open('/en/app/welcome?step=review', newcomerApi())
    expect(step(view)).toBe('purpose')
  })

  it('says what the API refuses, and is for newcomers only', async () => {
    const api = newcomerApi()
    api.on('POST', '/onboarding/complete', fail(422, 'validation_failed', { fields: { 'accounts.0.balance': ['Too much for one account.'] } }))
    const view = await open('/en/app/welcome', api)
    await tap(view, 'purpose-personal', 'next', 'currency-EGP', 'start')
    expect(view.get('form-error').text()).toBe('Too much for one account.')
    expect(view.path()).toContain('step=review')
  })

  it('never makes two workspaces when an answer gets lost', async () => {
    const api = newcomerApi()
    const complete = () => api.calls('POST', '/onboarding/complete')
    const view = await open('/en/app/welcome', api)
    await tap(view, 'purpose-personal', 'next', 'currency-EGP')
    api.on('POST', '/onboarding/complete', fail(504, 'gateway_timeout'))
    await tap(view, 'start', 'start')
    expect(complete()).toHaveLength(2)
    expect(complete()[1]!.headers['idempotency-key']).toBe(complete()[0]!.headers['idempotency-key'])

    // Changed answers wait while the first ones may still be at work.
    await tap(view, 'change', 'change-currency', 'currency-USD', 'start')
    expect(complete()).toHaveLength(2)
    expect(view.get('form-error').text()).toContain('Wait two minutes')

    // The first request did get through.
    api.workspaces = [{ ...personal }]
    await tap(view, 'start')
    expect(complete()).toHaveLength(2)
    expect(view.path()).toBe('/en/app')
  })

  it('tries again with a new key when the API said that it failed', async () => {
    const api = newcomerApi()
    const view = await open('/en/app/welcome', api)
    await tap(view, 'purpose-personal', 'next', 'currency-EGP')
    api.on('POST', '/onboarding/complete', fail(500, 'server_error'))
    await tap(view, 'start', 'start')
    const [first, second] = api.calls('POST', '/onboarding/complete')
    expect(second!.headers['idempotency-key']).not.toBe(first!.headers['idempotency-key'])
  })

  it('sends somebody who has a workspace home', async () => {
    const view = await open('/en/app/welcome', new FakeApi())
    expect(view.path()).toBe('/en/app')
  })
})

describe('the first questions, in own words', () => {
  it('asks for the agreement first, then fills in everything that was said', async () => {
    const api = newcomerApi()
    const view = await open('/en/app/welcome', api)
    await type(view, 'I am a freelance designer')
    expect(view.find('claude-consent').exists()).toBe(true)
    expect(api.calls('POST', '/onboarding/interpret')).toHaveLength(0)

    await tap(view, 'agree')
    expect(api.calls('POST', '/onboarding/interpret')[0]!.body).toEqual({ question: 'purpose', text: 'I am a freelance designer', answers: { purpose: null, name: null, currency: null, accounts: [] } })
    expect(step(view)).toBe('review')
    expect(view.wrapper.text()).toContain('I filled this in from your message.')
    expect(view.get('review').text()).toContain('CIB')

    await tap(view, 'start')
    expect(sent(api).body).toMatchObject({ was_typed: true, accounts: readAnswers.accounts })
  })

  it('keeps the words for somebody who would rather tap', async () => {
    const api = newcomerApi()
    const view = await open('/en/app/welcome', api)
    await type(view, 'My salary')
    await tap(view, 'refuse')
    expect(view.find('purpose-personal').exists()).toBe(true)
    expect((view.get('claude-text').element as HTMLTextAreaElement).value).toBe('My salary')
    expect(api.requests.some((request) => request.method !== 'GET')).toBe(false)
  })

  it('asks only what was not said', async () => {
    const api = newcomerApi({ has_agreed: true })
    api.on('POST', '/onboarding/interpret', () => ok({ data: { ...readAnswers, currency: null, accounts: [{ ...readAnswers.accounts[1], balance: null }] } }))
    const view = await open('/en/app/welcome', api)
    await type(view, 'freelancer, with CIB')
    expect(step(view)).toBe('currency')
    await tap(view, 'currency-EGP')
    expect(step(view)).toBe('balances')
    await tap(view, 'skip-balances')
    expect(step(view)).toBe('review')
  })

  it('keeps the currency of an account when that becomes the main one', async () => {
    const api = newcomerApi({ has_agreed: true })
    api.on('POST', '/onboarding/interpret', () => ok({ data: { ...readAnswers, currency: null, accounts: [{ type: 'bank', name: 'US dollar account', currency: 'USD', balance: { amount: 60_000, currency: 'USD' } }] } }))
    const view = await open('/en/app/welcome', api)
    await type(view, 'freelancer, 600 dollars in the bank')
    await tap(view, 'currency-USD')
    expect(step(view)).toBe('review')
    expect(view.wrapper.get('[data-testid^="review-account"]').text().replace(/\s/g, '')).toContain('USdollaraccount')
    expect(view.find('review-modules').exists()).toBe(false)
    await tap(view, 'start')
    expect(sent(api).body).toMatchObject({ currency: 'USD', accounts: [{ name: 'US dollar account', currency: 'USD', balance: { amount: 60_000, currency: 'USD' } }] })
  })

  it('gives the words back when Claude cannot be asked, and asks again for an agreement that is gone', async () => {
    const api = newcomerApi({ has_agreed: true })
    api.on('POST', '/onboarding/interpret', fail(503, 'ai_unavailable'))
    const view = await open('/en/app/welcome', api)
    await type(view, 'My salary')
    expect(view.find('typed-error').exists()).toBe(true)
    expect((view.get('claude-text').element as HTMLTextAreaElement).value).toBe('My salary')

    api.on('POST', '/onboarding/interpret', fail(403, 'ai_consent_required'))
    await type(view, 'My salary')
    expect(view.find('claude-consent').exists()).toBe(true)
  })

  it('says that Claude rests in place of the box, keeps the words, and the buttons go on', async () => {
    const api = newcomerApi({ has_agreed: true })
    api.on('POST', '/onboarding/interpret', fail(503, 'ai_paused'))
    const view = await open('/en/app/welcome', api)
    await type(view, 'My salary')
    expect(view.get('claude-paused').text()).toContain('My salary')
    expect(view.find('claude-box').exists()).toBe(false)
    expect(view.find('typed-error').exists()).toBe(false)
    await tap(view, 'purpose-personal', 'next', 'currency-EGP')
    expect(step(view)).toBe('review')
  })
})
