import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import { RIGHT_CODE } from '../../admin/tests/support/admin-api'
import { click, confirm, dialog, type View } from '../../admin/tests/support/view'
import * as data from './fixtures/operations'
import { OperationsApi } from './support/operations-api'

isolateTests()
beforeEach(() => void vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-31T16:12:10Z') }))
afterEach(() => void vi.useRealTimers())

const page = '/en/admin/system'
const TASKS = '/admin/system/failed-tasks'
const tile = (view: View, key: string) => view.wrapper.get(`[data-tile="${key}"]`).text()
const service = (view: View, key: string) => view.wrapper.get(`[data-service="${key}"]`)
const task = (view: View, id: string) => view.wrapper.find(`[data-task-id="${id}"]`)
async function press(view: View, id: string, button: string): Promise<void> {
  await task(view, id).get(`[data-testid="${button}"]`).trigger('click')
  await settle()
}
const flat = (text: string) => text.replace(/[\u2066-\u2069]/g, '').replace(/\s+/g, ' ').trim()

describe('the system page', () => {
  it('shows what waits, what failed, the services and the timed work', async () => {
    const view = await open(page, new OperationsApi())
    expect(view.wrapper.find('[data-nav-key="system"]').attributes('href')).toBe(page)
    expect(view.wrapper.text()).toContain('Checked just now')
    expect(tile(view, 'waiting')).toBe('Waiting tasks4oldest: 2 seconds')
    expect(tile(view, 'failed')).toBe('Failed tasks2since yesterday')
    expect(tile(view, 'emails')).toContain('37 of 100')
    expect(tile(view, 'files')).toContain('6,204 files')
    expect(view.wrapper.findAll('[data-service]')).toHaveLength(6)
    expect(service(view, 'queue').text()).toContain('2 workers running')
    expect(service(view, 'queue').text()).toContain('Working')
    expect(service(view, 'queue').find('svg').exists()).toBe(true)
    expect(service(view, 'mail').text()).toMatch(/Last sent today, \d\d:\d\d/)
    expect(view.wrapper.get('[data-timed="account:purge"]').text()).toMatch(/Remove closed accounts\s*every day at \d\d:\d\d\s*today, \d\d:\d\d/)
    expect(view.wrapper.get('[data-timed="model:prune"]').text()).toContain('Not yet')
    expect(view.wrapper.get('[data-timed="transactions:check-balances"]').text()).toContain('Failed')
    expect(flat(task(view, data.ids.invoice).text())).toMatch(/^Send an invoice by email\s?today, \d\d:\d\d · the mail service did not take it/)
  })

  it('still shows the rest of a half answer, and says what is wrong in words', async () => {
    const view = await open(page, new OperationsApi(data.broken))
    expect(tile(view, 'waiting')).toBe('Waiting tasks–no answer')
    expect(tile(view, 'files')).toContain('no answer')
    expect(tile(view, 'emails')).toContain('100 of 100')
    expect(service(view, 'queue').text()).toContain('Nothing works on the tasks')
    expect(service(view, 'queue').text()).toContain('Not working')
    expect(service(view, 'mail').text()).toContain('Needs a look')
    expect(service(view, 'claude').text()).toContain('Off')
    expect(view.find('timed-empty').exists()).toBe(true)
    expect(task(view, data.ids.invoice).exists()).toBe(true)
  })

  it('says of rates that never came that they never did, and not that they are old', async () => {
    const withRates = (state: 'warning' | 'down') => new OperationsApi({ ...data.healthy, services: [{ key: 'exchange_rates', state, last_at: null }] })
    let view = await open(page, withRates('warning'))
    expect(service(view, 'exchange_rates').text()).toContain('Never updated yet')
    expect(service(view, 'exchange_rates').text()).not.toContain('Older than')
    view.wrapper.unmount()
    // Nobody knows then.
    view = await open(page, withRates('down'))
    expect(service(view, 'exchange_rates').text()).not.toContain('Never')
    expect(service(view, 'exchange_rates').text()).toContain('We could not check them')
  })

  it('has words for what came with photos and the look at a month', async () => {
    const api = new OperationsApi({ ...data.healthy, timed: [{ ...data.healthy.timed[0]!, key: 'assistant:prune-photos' }] })
    api.tasks = [{ ...data.unknown, key: 'write_insight_job' }]
    const view = await open(page, api)
    expect(view.wrapper.get('[data-timed="assistant:prune-photos"]').text()).toContain('Remove old photos from the chats with Claude')
    expect(view.get('failed-tasks').text()).toContain('Write about a month')
  })

  it('shows no files as nothing, in a unit that people know', async () => {
    const view = await open(page, new OperationsApi({ ...data.healthy, files: { bytes: 0, count: 0 } }))
    expect(tile(view, 'files')).toContain('0 MB')
  })

  it('shows one part when the other does not come', async () => {
    const api = new OperationsApi()
    api.read('/admin/system', () => fail(503, 'service_unavailable'))
    const view = await open(page, api)
    expect(view.find('report-error').exists()).toBe(true)
    expect(task(view, data.ids.invoice).exists()).toBe(true)

    api.read('/admin/system', () => ok({ data: data.healthy }))
    api.read(TASKS, () => fail(503, 'service_unavailable'))
    await click(view, 'check-again')
    expect(view.find('figures').exists()).toBe(true)
    expect(view.find('failed-tasks').exists()).toBe(false)
    expect(view.find('error-state').exists()).toBe(true)
  })

  it('checks again, and keeps what it has when that fails', async () => {
    const api = new OperationsApi()
    const view = await open(page, api)
    api.report = { ...api.report, queue: { waiting: 0, oldest_seconds: null, workers: 2 } }
    await click(view, 'check-again')
    expect(tile(view, 'waiting')).toContain('nothing waits')
    api.read('/admin/system', () => fail(503, 'service_unavailable'))
    await click(view, 'check-again')
    expect(view.find('stale').exists()).toBe(true)
    expect(tile(view, 'waiting')).toContain('nothing waits')
  })

  it('has words for everything the contract names, and shows the key of anything else', async () => {
    const contract = readFileSync(join(import.meta.dirname, '../../../../../packages/contracts/openapi/operations.yaml'), 'utf8')
    const named = (from: string, to: string) => [...contract.slice(contract.indexOf(from), contract.indexOf(to)).matchAll(/`([\w:-]+)`/g)].map((match) => match[1]!)
    const timed = named('The name of the command or the job', 'A later module can bring another')
    const failed = named('Which kind of task', 'failed_at: {').flatMap((key) => (key === 'send_queued_notifications:' ? [] : /^[A-Z]/.test(key) ? [`send_queued_notifications:${key}`] : [key]))
    expect(timed).toContain('scheduled:process')
    expect(timed.length).toBeGreaterThan(8)
    expect(failed).toContain('send_invoice_mail')
    expect(failed.length).toBeGreaterThan(10)
    const api = new OperationsApi({ ...data.healthy, timed: [...timed, 'webhooks:clean'].map((key) => ({ ...data.healthy.timed[0]!, key, every: key === 'webhooks:clean' ? '0 9 * * 5' : 'day' })) })
    api.tasks = [...failed, 'deliver_webhook_job', 'send_queued_notifications:WebhookBroken'].map((key, index) => ({ ...data.unknown, id: `0192f0c4-7b1e-7000-8000-${String(index + 20).padStart(12, '0')}`, key }))
    const view = await open(page, api)
    const unnamed = (selector: string) => view.wrapper.findAll(`${selector} .text-row`).map((title) => flat(title.text())).filter((title) => /[a-z][_:][a-z]|[a-z][A-Z]/.test(title))
    expect(unnamed('[data-timed]')).toEqual(['webhooks:clean'])
    expect(unnamed('[data-task-id]')).toEqual(['deliver_webhook_job', 'Send an email: WebhookBroken'])
    expect(view.wrapper.get('[data-timed="webhooks:clean"]').text()).toContain('next on')
    expect(view.get('failed-tasks').text()).toContain('RuntimeException')
  })

  it('tries one again, with the second factor, and it leaves the list', async () => {
    const api = new OperationsApi()
    api.recent = false
    const view = await open(page, api)
    await press(view, data.ids.invoice, 'retry')
    expect(view.get('second-factor-about').text()).toBe('Try again: Send an invoice by email')
    await view.get('second-factor').get('input').setValue(RIGHT_CODE)
    await view.get('second-factor-form').trigger('submit')
    await settle()
    expect(task(view, data.ids.invoice).exists()).toBe(false)
    expect(view.get('toasts').text()).toContain('waiting for its turn')
    expect(tile(view, 'failed')).toContain('1')
  })

  it('tries all again and says what stayed', async () => {
    const api = new OperationsApi()
    api.takes = 1
    const view = await open(page, api)
    await click(view, 'retry-all')
    expect(view.get('toasts').text()).toContain('1 task is waiting')
    expect(view.get('failed-left').text()).toContain('1 task is still in the list')
    await click(view, 'retry-all')
    expect(view.find('failed-left').exists()).toBe(false)
    expect(view.get('nothing-failed').text()).toContain('Nothing failed.')
    expect(view.find('retry-all').exists()).toBe(false)
    expect(document.activeElement?.getAttribute('data-testid')).toBe('check-again')
  })

  it('offers only to remove what cannot be run again, and says why', async () => {
    const api = new OperationsApi()
    api.setTasks([data.tasks[0]!, data.answer])
    const view = await open(page, api)
    expect(task(view, data.ids.invoice).find('[data-testid="retry"]').exists()).toBe(true)
    expect(task(view, data.ids.invoice).text()).not.toContain("can't be run again")
    expect(task(view, data.ids.answer).find('[data-testid="retry"]').exists()).toBe(false)
    expect(task(view, data.ids.answer).find('[data-testid="remove"]').exists()).toBe(true)
    expect(task(view, data.ids.answer).text()).toContain("This can't be run again")
  })

  it('leaves those out of "Try all again", and says how many', async () => {
    const api = new OperationsApi()
    api.setTasks([...data.tasks, data.answer])
    const view = await open(page, api)
    await click(view, 'retry-all')
    expect(view.get('toasts').text()).toContain('2 tasks are waiting')
    expect(view.get('failed-skipped').text()).toContain("1 task was left out, because it can't be run again")
    expect(view.find('failed-left').exists()).toBe(false)
    // Nothing is left to try.
    expect(view.find('retry-all').exists()).toBe(false)
    expect(task(view, data.ids.answer).exists()).toBe(true)
  })

  it('takes the offer back when it came too late for one', async () => {
    const api = new OperationsApi()
    const view = await open(page, api)
    api.setTasks(data.tasks.map((item) => ({ ...item, can_retry: false })))
    const button = task(view, data.ids.invoice).get('[data-testid="retry"]')
    ;(button.element as HTMLElement).focus()
    await press(view, data.ids.invoice, 'retry')
    expect(view.get('failed-error').text()).toContain("This task can't be run again")
    expect(task(view, data.ids.invoice).find('[data-testid="retry"]').exists()).toBe(false)
    expect(document.activeElement).toBe(task(view, data.ids.invoice).get('[data-testid="remove"]').element)
  })

  it('removes one after asking', async () => {
    const api = new OperationsApi()
    const view = await open(page, api)
    await press(view, data.ids.confirmation, 'remove')
    expect(dialog(view).text()).toContain('Send a sign-up confirmation')
    expect(api.calls('DELETE', `${TASKS}/${data.ids.confirmation}`)).toHaveLength(0)
    await confirm(view)
    expect(task(view, data.ids.confirmation).exists()).toBe(false)
    expect(task(view, data.ids.invoice).exists()).toBe(true)
    expect(view.wrapper.findAll('dialog[open]')).toHaveLength(0)
  })

  it('takes one away that somebody else dealt with, and asks again when an answer got lost', async () => {
    const api = new OperationsApi()
    const view = await open(page, api)
    api.setTasks(data.tasks.slice(1))
    await press(view, data.ids.invoice, 'retry')
    expect(task(view, data.ids.invoice).exists()).toBe(false)
    expect(view.find('failed-error').exists()).toBe(false)
    expect(view.get('toasts').text()).toContain('not in the list any more')

    api.write('DELETE', `${TASKS}/*`, () => fail(502, 'server_error'))
    await press(view, data.ids.confirmation, 'remove')
    await confirm(view)
    expect(view.wrapper.findAll('dialog[open]')).toHaveLength(0)
    expect(view.get('failed-error').text()).toContain('could not see whether that was done')
    expect(task(view, data.ids.confirmation).exists()).toBe(true)
  })

  it('reads in Arabic too', async () => {
    const view = await open('/admin/system', new OperationsApi())
    expect(tile(view, 'waiting')).toContain('ثانيتان')
    expect(service(view, 'queue').text()).toContain('عاملان يعملان')
    expect(tile(view, 'failed')).toContain('منذ أمس')
  })
})
