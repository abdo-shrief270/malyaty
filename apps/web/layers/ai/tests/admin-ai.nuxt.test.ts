import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import { RIGHT_CODE } from '../../admin/tests/support/admin-api'
import { click, confirm, dialog, holdBack, plain, type View } from '../../admin/tests/support/view'
import { december } from './fixtures/admin-ai'
import { AdminAiApi } from './support/admin-ai-api'

isolateTests()
beforeEach(() => vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-31T15:00:00Z') }))
afterEach(() => vi.useRealTimers())

const path = '/en/admin/ai'
const flat = (text: string) => plain(text).replace(/\s+/g, ' ').trim()
const sent = (api: AdminAiApi) => api.calls('PATCH', '/admin/ai/settings').map((call) => call.body)
const isOn = (view: View) => view.get('ai-switch').get('button').attributes('aria-checked')
async function toggle(view: View): Promise<void> {
  await view.get('ai-switch').get('button').trigger('click')
  await settle()
}
async function setLimit(view: View, text: string): Promise<void> {
  await view.wrapper.get('input[name="limit"]').setValue(text)
  await view.get('limit-form').trigger('submit')
  await settle()
}

describe('what Claude costs', () => {
  it('shows the running month against its limit', async () => {
    const api = new AdminAiApi()
    const view = await open(path, api)
    expect(api.calls('GET', '/admin/ai')[0]!.query.has('month')).toBe(false)
    expect(flat(view.get('ai-total').text())).toContain('Spent this month$41.80of the $60 limit you set.')
    expect(view.get('ai-total').get('[role="progressbar"]').attributes('aria-valuenow')).toBe('70')
    expect(flat(view.get('ai-tiles').text())).toBe('Messages to Claude3,460People who used it286One message costs$0.012No answer1.3% Messages: 45')
    expect(flat(view.get('ai-uses').text())).toContain('Chat$37.62 · 90%')
    expect(flat(view.get('ai-failures').text())).toContain('Claude did not respond in time31')
    const top = flat(view.get('ai-workspaces').text())
    for (const part of ['Omar Hassan · Free', '212 of 250', '$3.10', 'No limit']) expect(top).toContain(part)
    expect(view.find('ai-paused').exists()).toBe(false)
  })

  it('has every day in the chart and in a list that can be read out', async () => {
    const view = await open(path, new AdminAiApi())
    expect(view.wrapper.findAll('[data-day]')).toHaveLength(31)
    expect(view.wrapper.findAll('[data-testid="dearest-day"]').map((label) => label.text())).toEqual(['$2.84'])
    const rows = view.get('daily-list').findAll('tbody tr')
    expect(rows).toHaveLength(31)
    expect(flat(rows[30]!.text())).toBe('31 Dec$2.84568')
  })

  it('goes to another month in the address, and back to this one', async () => {
    const api = new AdminAiApi()
    const view = await open(path, api)
    expect(view.get('month-after').attributes('disabled')).toBeDefined()
    await click(view, 'month-before')
    expect(view.path()).toBe(`${path}?month=2026-11`)
    expect(api.calls('GET', '/admin/ai').at(-1)!.query.get('month')).toBe('2026-11')
    expect(flat(view.get('ai-total').text())).toBe('Spent in November 2026$0.00 An estimate: the exact bill is in the Claude Console.')
    expect(view.wrapper.text()).toContain('Nobody used Claude in this month.')
    // The settings are of now.
    expect(view.find('ai-limits').exists()).toBe(true)
    await click(view, 'month-after')
    expect(view.path()).toBe(path)
  })

  it.each(['2027-03', '2025-12', '2026-13', 'x'])('takes %s in the address as this month', async (month) => {
    const api = new AdminAiApi()
    await open(`${path}?month=${month}`, api)
    expect(api.calls('GET', '/admin/ai').map((call) => call.query.has('month'))).toEqual([false])
  })

  it('says when it cannot load', async () => {
    const view = await open(path, new AdminAiApi().read('/admin/ai', () => fail(500, 'server_error')))
    expect(view.find('error-state').exists()).toBe(true)
    expect(view.find('ai-limits').exists()).toBe(false)
  })

  it('says when there is no key and when a cost is not known, also of a call that timed out', async () => {
    const view = await open(path, new AdminAiApi({ is_configured: false, total: { ...december.total, unpriced_calls: 7 } }))
    expect(view.find('no-key').exists()).toBe(true)
    expect(view.get('unpriced').text()).toContain('7')
    expect(view.get('unpriced').text()).toContain('did not answer in time')
    expect(view.get('unpriced').text()).toContain('missing in every cost here')
  })

  it('shows what the limit counts, which can be more than the costs that are known', async () => {
    const view = await open(path, new AdminAiApi({ settings: { ...december.settings, counted_micros: 57_000_000 }, total: { ...december.total, unpriced_calls: 7 } }))
    expect(flat(view.get('ai-total').text())).toContain('Spent this month$57.00of the $60 limit you set.')
    expect(view.get('ai-total').get('[role="progressbar"]').attributes('aria-valuenow')).toBe('95')
    expect(view.get('unpriced').text()).toContain('the dearest price')
    // That is of this month.
    await click(view, 'month-before')
    expect(flat(view.get('ai-total').text())).toContain('Spent in November 2026$0.00')
  })

  it('takes nothing from an answer that comes after the one for another month', async () => {
    const api = new AdminAiApi()
    const view = await open(path, api)
    await click(view, 'month-before')
    const letThrough = holdBack('GET', '/admin/ai')
    await click(view, 'month-after')
    api.settings = { ...api.settings, monthly_limit_micros: 90_000_000 }
    await click(view, 'month-before')
    await letThrough()
    expect(flat(view.get('ai-total').text())).toContain('Spent in November 2026')
    expect((view.wrapper.get('input[name="limit"]').element as HTMLInputElement).value).toBe('90')
  })
})

it('names a look at a month among the uses, and shows one it does not know by its key', async () => {
  const kinds = [{ kind: 'insight', cost_micros: 2_000_000, calls: 200 }, { kind: 'rules', cost_micros: 1_000_000, calls: 90 }] as unknown as typeof december.kinds
  const view = await open(path, new AdminAiApi({ kinds }))
  expect(view.get('ai-uses').get('[data-use="insight"]').text()).toContain('A look at a month')
  expect(view.get('ai-uses').get('[data-use="rules"] span').text()).toBe('rules')
})

describe('stopping Claude', () => {
  it('asks first, takes the second factor, and says that it is paused', async () => {
    const api = new AdminAiApi()
    api.recent = false
    const view = await open(path, api)
    await toggle(view)
    expect(sent(api)).toEqual([])
    expect(dialog(view).text()).toContain('Switch Claude off for everybody?')
    await confirm(view)
    await view.get('second-factor-form').get('input').setValue(RIGHT_CODE)
    await view.get('second-factor-form').trigger('submit')
    await settle()
    expect(sent(api).at(-1)).toEqual({ is_enabled: false })
    expect(isOn(view)).toBe('false')
    expect(view.get('ai-paused').text()).toContain('switched off for everybody')

    await toggle(view)
    expect(sent(api).at(-1)).toEqual({ is_enabled: true })
    expect(view.find('ai-paused').exists()).toBe(false)
  })

  it('changes nothing on the screen when it is refused, and looks again when the answer got lost', async () => {
    const api = new AdminAiApi()
    const view = await open(path, api)
    api.write('PATCH', '/admin/ai/settings', fail(422, 'validation_failed'))
    await toggle(view)
    await confirm(view)
    expect(isOn(view)).toBe('true')
    expect(dialog(view).find('[role="alert"]').exists()).toBe(true)
    api.write('PATCH', '/admin/ai/settings', () => {
      api.settings = { ...api.settings, is_enabled: false, is_paused: true, paused_because: 'off' }
      return fail(502, 'server_error')
    })
    await confirm(view)
    expect(isOn(view)).toBe('false')
    expect(dialog(view).text()).toContain('could not see whether this was saved')
  })

  it('takes a limit in dollars, and none', async () => {
    const api = new AdminAiApi()
    const view = await open(path, api)
    expect((view.wrapper.get('input[name="limit"]').element as HTMLInputElement).value).toBe('60')
    for (const wrong of ['0.5', '10001', 'much', '7,5']) await setLimit(view, wrong)
    expect(view.wrapper.get('input[name="limit"]').attributes('aria-invalid')).toBe('true')
    expect(view.get('ai-limits').text()).toContain('from 1 to 10,000')
    expect(sent(api)).toEqual([])
    await setLimit(view, '٧٥٫٥')
    expect(sent(api)).toEqual([{ monthly_limit_micros: 75_500_000 }])
    expect(flat(view.get('toasts').text())).toContain('$75.50 a month')
    expect((view.wrapper.get('input[name="limit"]').element as HTMLInputElement).value).toBe('75.50')
    await setLimit(view, '')
    expect(sent(api).at(-1)).toEqual({ monthly_limit_micros: null })
    expect(flat(view.get('ai-total').text())).toContain('There is no limit.')
  })

  it('asks before a limit that stops Claude at once', async () => {
    const api = new AdminAiApi()
    const view = await open(path, api)
    await setLimit(view, '40')
    expect(sent(api)).toEqual([])
    expect(plain(dialog(view).text())).toContain('already cost $41.80')
    await confirm(view)
    expect(sent(api)).toEqual([{ monthly_limit_micros: 40_000_000 }])
    expect(view.get('ai-paused').text()).toContain('It answers again on 1 January')
  })

  it('asks by what the limit counts', async () => {
    const api = new AdminAiApi({ settings: { ...december.settings, counted_micros: 57_000_000 } })
    const view = await open(path, api)
    await setLimit(view, '50')
    expect(sent(api)).toEqual([])
    expect(plain(dialog(view).text())).toContain('already cost $57.00')
  })

  it('reads the running month first when an earlier one is open', async () => {
    const api = new AdminAiApi()
    const view = await open(`${path}?month=2026-11`, api)
    await setLimit(view, '40')
    expect(sent(api)).toEqual([])
    expect(plain(dialog(view).text())).toContain('already cost $41.80')
    expect(flat(view.get('ai-total').text())).toContain('Spent in November 2026')
    await confirm(view)
    expect(sent(api)).toEqual([{ monthly_limit_micros: 40_000_000 }])
    // One that stops nothing is just saved.
    await setLimit(view, '80')
    expect(sent(api)).toHaveLength(2)
  })

  it('asks without an amount when nobody can say what this month cost', async () => {
    const api = new AdminAiApi()
    const view = await open(`${path}?month=2026-11`, api)
    api.read('/admin/ai', () => fail(503, 'service_unavailable'))
    await setLimit(view, '70')
    expect(sent(api)).toEqual([])
    expect(dialog(view).text()).toContain('We could not see what this month cost')
    expect(dialog(view).text()).not.toContain('$')
    await confirm(view)
    expect(sent(api)).toEqual([{ monthly_limit_micros: 70_000_000 }])
  })

  it('keeps what is typed while the limit is saved', async () => {
    const view = await open(path, new AdminAiApi())
    const letThrough = holdBack('PATCH', '/admin/ai/settings')
    await setLimit(view, '75.5')
    await view.wrapper.get('input[name="limit"]').setValue('80')
    await letThrough()
    expect((view.wrapper.get('input[name="limit"]').element as HTMLInputElement).value).toBe('80')
  })
})

it('speaks Arabic', async () => {
  const view = await open('/admin/ai', new AdminAiApi({ settings: { is_enabled: false, monthly_limit_micros: null, is_paused: true, paused_because: 'off', counted_micros: null } }))
  expect(view.get('ai-paused').text()).toContain('Claude متوقف عند الجميع')
  expect(view.get('month').text()).toContain('ديسمبر 2026')
  expect(view.wrapper.text()).not.toContain('claude.admin')
})
