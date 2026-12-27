import type { Capabilities, UiPrefs } from '~/types/api'
import type { ByCategoryReport, CashFlowReport, Days, ReportInterval, TrendReport } from '#layers/reports/app/types/reports'
import * as shell from '../../../../tests/fixtures/data'
import { fail, ok, type FakeRequest } from '../../../../tests/support/fake-api'
import { everyKey as otherKeys, TransactionsApi } from '../../../transactions/tests/support/transactions-api'
import * as data from '../fixtures/reports'

export const everyKey = [...otherKeys, 'reports.view']

/**
 * The routes of /contracts/openapi/reports.yaml and dashboard.yaml with sample answers, beside those of the transactions.
 * The preferences are kept, and the capabilities follow them as the API's do.
 */
export class ReportsApi extends TransactionsApi {
  byCategory: (request: FakeRequest) => ByCategoryReport = ({ query }) => (query.get('type') === 'income' ? data.received : data.byCategory)
  trend: (period: Days, interval: ReportInterval) => TrendReport = (period, interval) => data.trend(period, interval)
  cashFlow: (period: Days, interval: ReportInterval) => CashFlowReport = (period, interval) => data.cashFlow(period, 4_000_000, () => ({ income: 1_845_000, expense: 1_243_000 }), { interval })
  widgets: Record<string, unknown> = { month_summary: data.monthSummary, top_categories: data.topCategories }
  prefs: Record<string, UiPrefs> = {}
  /** The widgets by workspace, as the API has them without preferences. */
  private readonly all: Record<string, Capabilities['widgets']> = {}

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
      this.all[workspace] = this.capabilities[workspace].widgets
      this.prefs[workspace] = { ...shell.uiPrefs, dashboard_layout: { order: [], hidden: [] } }
    }
    const of = ({ headers }: FakeRequest): string => headers['x-workspace-id'] ?? ''
    const days = ({ query }: FakeRequest): Days => ({ from: query.get('from') ?? data.december.from, to: query.get('to') ?? data.december.to })
    const interval = ({ query }: FakeRequest) => (query.get('interval') ?? 'month') as ReportInterval

    this.on('GET', '/reports/by-category', (request) => ok({ data: { ...this.byCategory(request), period: days(request) } }))
    this.on('GET', '/reports/trend', (request) => ok({ data: this.trend(days(request), interval(request)) }))
    this.on('GET', '/reports/cash-flow', (request) => (['contact_id', 'tag_id', 'category_id'].some((name) => request.query.has(`filter[${name}]`)) ? fail(422, 'validation_failed', { fields: { 'filter.tag_id': ['Not here.'] } }) : ok({ data: this.cashFlow(days(request), interval(request)) })))
    this.on('GET', '/dashboard', (request) => {
      const wanted = request.query.get('keys')?.split(',')
      const widgets = this.capabilities[of(request)]!.widgets.filter((widget) => !wanted || wanted.includes(widget.key))
      return ok({ widgets: widgets.map(({ key }) => ({ key, data: this.widgets[key] ?? null })) })
    })
    this.on('GET', '/me/ui-prefs', (request) => ok({ data: this.prefs[of(request)] }))
    this.on('PUT', '/me/ui-prefs', (request) => {
      this.arrange(of(request), request.body as unknown as UiPrefs)
      return ok({ data: this.prefs[of(request)] })
    })
  }

  /** Whatever the request leaves out goes back to the default. */
  arrange(workspace: string, { hidden_modules = [], dashboard_layout: layout = { order: [], hidden: [] }, nav_order = [], quick_actions = [] }: Partial<UiPrefs>): void {
    this.prefs[workspace] = { hidden_modules, dashboard_layout: layout, nav_order, quick_actions }
    const place = (key: string): number => (layout.order.includes(key) ? layout.order.indexOf(key) : layout.order.length)
    const widgets = this.all[workspace]!.filter((widget) => !layout.hidden.includes(widget.key)).sort((a, b) => place(a.key) - place(b.key))
    this.capabilities[workspace] = { ...this.capabilities[workspace]!, widgets }
  }

  /** A widget the API has for everybody, as a module of tomorrow would. */
  addWidget(key: string, size = 'md', first = false): void {
    for (const workspace of Object.keys(this.all)) {
      this.all[workspace] = first ? [{ key, size }, ...this.all[workspace]!] : [...this.all[workspace]!, { key, size }]
      this.arrange(workspace, this.prefs[workspace]!)
    }
  }
}

/** A member who may only look. */
export const viewer = (): ReportsApi => new ReportsApi(['reports.view', 'transactions.view', 'accounts.view', 'categories.view', 'contacts.view'])
