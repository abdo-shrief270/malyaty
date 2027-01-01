import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests } from '../../../tests/support/nuxt'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import * as data from './fixtures/reports'
import { everyKey, ReportsApi, viewer } from './support/reports-api'
import { onFixtureDay, openPage, toShop } from './support/view'

// The page /app/reports/make: a report somebody puts together, and its files.
isolateTests()
beforeEach(onFixtureDay)
beforeEach(() => void (last = null))

const path = '/en/app/reports/make'
/** One app at a time: the page before it is closed first. */
let last: Awaited<ReturnType<typeof openPage>> | null = null
async function opens(address: string, api: ReportsApi) {
  last?.wrapper.unmount()
  return (last = await openPage(address, api))
}
const asked = (api: ReportsApi) => api.calls('POST', '/reports/custom').at(-1)?.body

describe('the report', () => {
  it('is this year by category at first, and says what is not counted', async () => {
    const api = new ReportsApi()
    const view = await opens(path, api)
    expect(asked(api)).toEqual({ show: 'spending', by: 'category', from: '2026-01-01', to: '2026-12-31', filter: {} })
    expect(view.text('custom-report')).toMatch(/^Spending in 2026 EGP 308,000 Rent EGP 108,000 35% Groceries EGP 66,400 22%/)
    expect(view.text('not-counted')).toBe('Lent and borrowed Not counted in the numbers above Lent EGP 5,000 Paid back to you EGP 2,000 Borrowed EGP 8,000')
    // Each bar beside the longest.
    expect(view.wrapper.findAll('.custom-bar > span').slice(0, 2).map((bar) => bar.attributes('style'))).toEqual(['width: 100%;', expect.stringMatching(/^width: 61\.48/)])
    expect(view.part('[data-testid="back"]').attributes('href')).toBe('/en/app/reports')
  })

  it('says it in Arabic', async () => {
    const view = await opens('/app/reports/make', new ReportsApi())
    expect(view.text('page-title')).toBe('أنشئ تقريرًا')
    expect(view.text('custom-report')).toMatch(/^المصروفات في 2026 308,000 ج\.م/)
  })

  it('keeps what was chosen in the address', async () => {
    const api = new ReportsApi()
    const view = await opens(path, api)
    await view.choose('show', 'flow')
    await view.choose('by', 'month')
    await view.choose('account', accountIds.cash)
    expect(asked(api)).toEqual({ show: 'flow', by: 'month', from: '2026-01-01', to: '2026-12-31', filter: { account_id: accountIds.cash } })
    expect(view.text('custom-report')).toMatch(/^Money in and out in 2026 EGP 9,000 November 2026 EGP -?.*1,000 EGP 5,000 in, EGP 6,000 out/)

    const again = new ReportsApi()
    await opens(`${path}?show=income&by=project&from=2026-07-01&to=2026-07-31&account=${accountIds.cash}`, again)
    expect(asked(again)).toEqual({ show: 'income', by: 'project', from: '2026-07-01', to: '2026-07-31', filter: { account_id: accountIds.cash } })
  })

  it('offers what the API offers, and nothing of a module that is off', async () => {
    const api = new ReportsApi()
    api.on('GET', '/reports/groups', ok({ data: data.groups.slice(0, 2) }))
    const view = await opens(`${path}?by=project&show=nonsense`, api)
    expect(view.wrapper.findAll('select[name="by"] option').map((option) => option.text())).toEqual(['Category', 'Month'])
    expect(asked(api)).toMatchObject({ show: 'spending', by: 'category' })
  })

  it('names days that are no year and no month', async () => {
    const view = await opens(`${path}?from=2026-12-05&to=2026-12-11`, new ReportsApi())
    expect(view.text('custom-report')).toMatch(/^Spending, 5 ?– ?11 Dec 2026 /)
    const month = await opens(`${path}?from=2026-07-01&to=2026-07-31`, new ReportsApi())
    expect(month.text('custom-report')).toMatch(/^Spending in Jul 2026 /)
  })

  it('asks for nothing while the days make no sense', async () => {
    const api = new ReportsApi()
    const view = await opens(`${path}?from=2026-12-05&to=2026-12-01`, api)
    expect(view.wrapper.text()).toContain('This day is before the first one.')
    expect(api.calls('POST', '/reports/custom')).toEqual([])
    expect(view.get('save-pdf').attributes('disabled')).toBeDefined()
  })

  it('says when there is nothing, and when tags overlap', async () => {
    const api = new ReportsApi()
    api.custom = () => data.nothingCustom
    const view = await opens(path, api)
    expect(view.text('custom-empty')).toBe('Nothing was spent in these days.')
    expect(view.has('not-counted')).toBe(false)
    api.custom = () => ({ ...data.customSpending, is_overlapping: true })
    await view.choose('by', 'month')
    expect(view.text('overlapping')).toContain('once in the total')
  })

  it('tries again after an error, and takes away an account that is gone', async () => {
    const api = new ReportsApi()
    api.on('GET', '/reports/groups', fail(500, 'server_error'))
    const view = await opens(path, api)
    expect(api.calls('POST', '/reports/custom')).toEqual([])
    api.on('GET', '/reports/groups', ok({ data: data.groups })).on('POST', '/reports/custom', ({ body }) =>
      (body!.filter as Record<string, string>).account_id ? fail(422, 'validation_failed', { fields: { 'filter.account_id': ['Gone.'] } }) : ok({ data: data.customSpending }))
    await view.click(view.wrapper.findAll('#report button').at(-1)!.element)
    expect(view.has('custom-report')).toBe(true)
    await view.choose('account', accountIds.cash)
    await view.press('filter-gone-clear')
    expect(view.has('custom-report')).toBe(true)
    expect(view.part('select[name="account"]').element).toHaveProperty('value', '')
  })

  it('is not for somebody who may not see reports', async () => {
    const none = new ReportsApi(everyKey.filter((key) => key !== 'reports.view'))
    const view = await opens(path, none)
    expect(view.has('custom-bar')).toBe(false)
    expect(view.has('save-pdf')).toBe(false)
    expect(none.calls('GET', '/reports/groups')).toEqual([])
  })

  it('has no accounts for somebody who may not see them', async () => {
    const view = await opens(path, new ReportsApi(['reports.view']))
    expect(view.has('custom-report')).toBe(true)
    expect(view.wrapper.find('select[name="account"]').exists()).toBe(false)
  })

  it('is for a viewer as well, files included', async () => {
    const view = await opens(path, viewer())
    expect(view.text('custom-report')).toContain('Rent')
    expect(view.has('save-csv')).toBe(true)
  })

  it('is one step from the reports', async () => {
    const view = await opens('/en/app/reports', new ReportsApi())
    expect(view.get('make-report').attributes('href')).toBe(path)
  })
})

describe('the files', () => {
  const names: string[] = []
  const contents: Blob[] = []
  beforeEach(() => {
    names.length = contents.length = 0
    vi.spyOn(URL, 'createObjectURL').mockImplementation((content) => `blob:${contents.push(content as Blob)}`)
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
      if (this.download) names.push(this.download)
    })
  })
  /** The clock of the fixtures, standing still until later(). */
  const stopClock = () => vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'], now: new Date('2026-12-22T09:00:00Z') })

  /** So many seconds later. */
  async function later(seconds: number): Promise<void> {
    for (let tenth = 0; tenth < seconds * 10; tenth++) await vi.advanceTimersByTimeAsync(100)
  }
  async function onPage(api: ReportsApi) {
    const view = await opens(path, api)
    stopClock()
    const save = async (format: string, seconds = 3) => {
      ;(view.get(`save-${format}`).element as HTMLElement).click()
      await later(seconds)
    }
    return { ...view, save }
  }

  it('asks for the report on screen, waits and saves the file', async () => {
    const api = new ReportsApi()
    api.files = ['queued', 'queued', 'ready']
    const view = await onPage(api)
    await view.save('xlsx', 1)
    expect(api.calls('POST', '/reports/export').map(({ body }) => body)).toEqual([{ report: 'custom', format: 'xlsx', show: 'spending', by: 'category', from: '2026-01-01', to: '2026-12-31', filter: {} }])
    expect(view.text('file-status')).toContain('The file is being made.')
    expect(view.get('save-xlsx').attributes('aria-busy')).toBe('true')
    // The others and the rest of the page go on.
    expect(view.get('save-pdf').attributes('disabled')).toBeUndefined()
    expect(names).toEqual([])
    await later(5)
    expect(names).toEqual(['spending-by-category-2026-01-01-to-2026-12-31.xlsx'])
    expect(contents[0]!.type).toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
    expect(view.text('file-status')).toBe('Saved: spending-by-category-2026-01-01-to-2026-12-31.xlsx')
    expect(api.calls('GET', `/exports/${data.queuedFile.id}/download`)[0]!.headers['x-workspace-id']).toBeTruthy()
  })

  it.each([
    ['it failed', (api: ReportsApi) => (api.files = ['failed']), 'The file could not be made. Try again.'],
    ['there were too many', (api: ReportsApi) => api.on('POST', '/reports/export', fail(429, 'rate_limited', { retry_after: 3000 })), 'Many files were made in a short time. Try again later.'],
    ['the right is gone', (api: ReportsApi) => api.on('GET', '/exports/*/download', fail(403, 'forbidden')), 'This file is not there for you any more. Look at the report and save it again.'],
    ['the server is down', (api: ReportsApi) => api.on('GET', '/exports/*', fail(503, 'service_unavailable')), 'API message for service_unavailable'],
  ])('says so when %s', async (_what, arrange, words) => {
    const api = new ReportsApi()
    arrange(api)
    const view = await onPage(api)
    await view.save('pdf', 6)
    expect(view.text('file-problem')).toContain(words)
    expect(names).toEqual([])
    expect(view.get('save-pdf').attributes('disabled')).toBeUndefined()
    // The next try begins without it.
    api.files = ['ready']
    api.on('POST', '/reports/export', { status: 202, body: { data: data.queuedFile } }).on('GET', '/exports/*', ok({ data: data.readyFile })).on('GET', '/exports/*/download', ok('x'))
    await view.save('pdf')
    expect(view.has('file-problem')).toBe(false)
    expect(names).toHaveLength(1)
  })

  it('asks again when one answer is lost on the way', async () => {
    const api = new ReportsApi()
    let turn = 0
    api.on('GET', '/exports/*', () => (turn++ ? ok({ data: data.readyFile }) : fail(502, 'server_error')))
    const view = await onPage(api)
    await view.save('pdf', 4)
    expect(names).toHaveLength(1)
  })

  it('saves nothing after the page or the workspace was left', async () => {
    const api = new ReportsApi()
    const view = await onPage(api)
    await view.save('pdf', 0.3)
    onFixtureDay()
    await toShop()
    stopClock()
    await later(5)
    expect(names).toEqual([])
    expect(api.calls('GET', `/exports/${data.queuedFile.id}/download`)).toEqual([])
  })
})
