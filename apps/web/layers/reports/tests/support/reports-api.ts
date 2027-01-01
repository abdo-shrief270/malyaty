import type { ByCategoryReport, CashFlowReport, CustomReport, Days, ReportExport, ReportFileFormat, ReportInterval, TrendReport } from '#layers/reports/app/types/reports'
import * as shell from '../../../../tests/fixtures/data'
import { fail, ok, type FakeRequest } from '../../../../tests/support/fake-api'
import { HomeLayouts } from '../../../../tests/support/home-layouts'
import { everyKey as otherKeys, TransactionsApi } from '../../../transactions/tests/support/transactions-api'
import * as data from '../fixtures/reports'

export const everyKey = [...otherKeys, 'reports.view']

/**
 * The routes of /packages/contracts/openapi/reports.yaml and dashboard.yaml with sample answers, beside those of the transactions.
 * The home page can be arranged (HomeLayouts).
 */
export class ReportsApi extends TransactionsApi {
  byCategory: (request: FakeRequest) => ByCategoryReport = ({ query }) => (query.get('type') === 'income' ? data.received : data.byCategory)
  trend: (period: Days, interval: ReportInterval) => TrendReport = (period, interval) => data.trend(period, interval)
  cashFlow: (period: Days, interval: ReportInterval) => CashFlowReport = (period, interval) => data.cashFlow(period, 4_000_000, () => ({ income: 1_845_000, expense: 1_243_000 }), { interval })
  custom: (question: Record<string, unknown>) => CustomReport = ({ show, from, to }) => ({ ...(show === 'flow' ? data.customFlow : data.customSpending), show: show as CustomReport['show'], period: { from, to } as Days })
  /** What GET /exports/{id} says, one after the other; the last one stays. */
  files: ReportExport['status'][] = ['queued', 'ready']
  widgets: Record<string, unknown> = { month_summary: data.monthSummary, top_categories: data.topCategories }
  readonly layouts: HomeLayouts

  constructor(keys: string[] = everyKey) {
    super(keys)
    for (const workspace of [shell.ids.personal, shell.ids.shop]) {
      const before = this.capabilities[workspace]!
      const sees = keys.includes('reports.view')
      this.capabilities[workspace] = {
        ...before,
        nav: [...before.nav, ...(sees ? [{ key: 'reports', route: '/app/reports', icon: 'chart-pie' }] : [])],
        widgets: [...before.widgets, ...(sees ? [{ key: 'month_summary', size: 'md' }, { key: 'top_categories', size: 'md' }] : [])],
      }
    }
    this.layouts = new HomeLayouts(this)
    const of = ({ headers }: FakeRequest): string => headers['x-workspace-id'] ?? ''
    const days = ({ query }: FakeRequest): Days => ({ from: query.get('from') ?? data.december.from, to: query.get('to') ?? data.december.to })
    const interval = ({ query }: FakeRequest) => (query.get('interval') ?? 'month') as ReportInterval

    this.on('GET', '/reports/by-category', (request) => ok({ data: { ...this.byCategory(request), period: days(request) } }))
    this.on('GET', '/reports/trend', (request) => ok({ data: this.trend(days(request), interval(request)) }))
    this.on('GET', '/reports/cash-flow', (request) => (['contact_id', 'tag_id', 'category_id'].some((name) => request.query.has(`filter[${name}]`)) ? fail(422, 'validation_failed', { fields: { 'filter.tag_id': ['Not here.'] } }) : ok({ data: this.cashFlow(days(request), interval(request)) })))
    let format: ReportFileFormat = 'pdf'
    const named = (file: ReportExport): ReportExport => ({ ...file, format, file_name: file.file_name.replace('pdf', format) })
    this.on('GET', '/reports/groups', ok({ data: data.groups }))
    this.on('POST', '/reports/custom', ({ body }) => ok({ data: this.custom(body!) }))
    this.on('POST', '/reports/export', ({ body }) => {
      format = body!.format as ReportFileFormat
      return { status: 202, body: { data: named(data.queuedFile) } }
    })
    this.on('GET', '/exports/*', () => ok({ data: named({ ...data.readyFile, status: this.files.length > 1 ? this.files.shift()! : this.files[0]! }) }))
    this.on('GET', '/exports/*/download', ok('the file'))
    this.on('GET', '/dashboard', (request) => {
      const wanted = request.query.get('keys')?.split(',')
      const widgets = this.capabilities[of(request)]!.widgets.filter((widget) => !wanted || wanted.includes(widget.key))
      return ok({ widgets: widgets.map(({ key }) => ({ key, data: this.widgets[key] ?? null })) })
    })
  }
}

/** A member who may only look. */
export const viewer = (): ReportsApi => new ReportsApi(['reports.view', 'transactions.view', 'accounts.view', 'categories.view', 'contacts.view'])
