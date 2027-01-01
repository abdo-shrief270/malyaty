import type { Forecast, ForecastMovement, ForecastSettings, SafeToSpend } from '#layers/forecast/app/types/forecast'
import type { CalendarAnswer, CalendarEntry, CalendarFeed } from '#layers/calendar/app/types/calendar'
import type { Scenario, ScenarioAdjustment, ScenarioIgnored, ScenarioView } from '#layers/planning/app/types/planning'
import * as shell from '../../../../tests/fixtures/data'
import { fail, noContent, ok, type FakeHandler, type FakeResponse } from '../../../../tests/support/fake-api'
import { addDays, daysBetween } from '../../../projects/app/utils/work'
import { everyKey as otherKeys, GoalsApi } from '../../../goals/tests/support/goals-api'
import { item } from '../../../scheduled/tests/fixtures/scheduled'
import * as data from '../fixtures/planned'

export const everyKey = [...otherKeys, ...data.plannedKeys]
const egp = (amount: number) => ({ amount, currency: 'EGP' })
const signed = ({ direction, worth, counts }: ForecastMovement): number => (counts && worth ? (direction === 'in' ? worth.amount : -worth.amount) : 0)
const addMonths = (day: string, count: number): string => {
  const [year, month, date] = day.split('-').map(Number) as [number, number, number]
  return new Date(Date.UTC(year, month - 1 + count, Math.min(date, new Date(Date.UTC(year, month + count, 0)).getUTCDate()))).toISOString().slice(0, 10)
}

/** The routes of forecast.yaml, planning.yaml and calendar.yaml over what is planned in memory: enough of the rules for the screens. */
export class PlannedApi extends GoalsApi {
  today = data.today
  inAccounts = data.inAccounts.amount
  movements: ForecastMovement[] = data.movements
  recorded: CalendarEntry[] = data.recordedEntries
  missing: string[] = []
  settings: ForecastSettings = data.settings
  scenarios: Scenario[] = data.scenarios
  feeds: CalendarFeed[] = []
  private readonly kept = new Map<string, FakeResponse>()

  constructor(keys: string[] = everyKey) {
    super(keys)
    const has = (key: string): boolean => keys.includes(key)
    this.extend({
      nav: [
        ...(has('scheduled.view') ? [{ key: 'scheduled', route: '/app/scheduled', icon: 'calendar-clock' }] : []),
        ...(has('calendar.view') ? [{ key: 'calendar', route: '/app/calendar', icon: 'calendar-days' }] : []),
        ...(has('forecast.view') ? [{ key: 'forecast', route: '/app/ahead', icon: 'trending-up' }] : []),
      ],
      widgets: [...(has('forecast.view') ? [{ key: 'safe_to_spend', size: 'lg' }, { key: 'forecast_chart', size: 'lg' }] : []), ...(has('scheduled.view') ? [{ key: 'upcoming', size: 'md' }] : [])],
    })
    this.widgetData.upcoming = () => ({ occurrences: [], count: 0 })
    const to = (query: URLSearchParams): string => addMonths(this.today, Number(query.get('months') ?? 3))

    this.on('GET', '/safe-to-spend', () => ok({ data: this.safe() }))
    this.on('GET', '/forecast', ({ query }) => ok({ data: this.forecast(to(query)) }))
    this.on('GET', '/forecast/settings', () => ok({ data: this.settings }))
    this.on('PUT', '/forecast/settings', ({ body }) => {
      this.settings = { ...this.settings, ...body }
      return ok({ data: this.settings })
    })

    this.on('GET', '/scheduled-items', (request) => {
      const own = (id: string, title: string, amount: number) => item(id, title, { amount: egp(amount * 100) })
      return this.page([own(data.ids.electricity, 'Electricity and internet', 1350), own(data.ids.rent, 'Rent', 9000), own(data.ids.salary, 'Salary', 22_000)], request)
    })

    this.on('GET', '/scenarios', ({ query }) => ok({ data: this.scenarios.map((scenario) => {
      const { lowest_with_changes: lowest, difference, ignored } = this.scenarioView(scenario.adjustments, to(query))
      return { ...scenario, outcome: { lowest, difference, ignored } }
    }) }))
    this.on('POST', '/scenarios', ({ body, headers }) => this.once(headers['idempotency-key'], () => {
      if (this.scenarios.length >= 20) return fail(409, 'scenario_limit_reached')
      const input = body as unknown as Pick<Scenario, 'name' | 'adjustments'>
      const made = this.scenarioOf({ id: this.makeOwnId(), ...input, items: [], outcome: null, can: { update: true, delete: true }, created_at: `${this.today}T09:00:00Z` })
      this.scenarios = [made, ...this.scenarios]
      return { status: 201, body: { data: made } }
    }))
    this.on('POST', '/scenarios/preview', ({ body }) => ok({ data: this.scenarioView(body!.adjustments as ScenarioAdjustment[], addMonths(this.today, Number(body!.months ?? 3))) }))
    const one = (answer: (found: Scenario, body: Partial<Scenario>, query: URLSearchParams) => FakeResponse): FakeHandler => ({ body, query }, [id]) => {
      const found = this.scenarios.find((scenario) => scenario.id === id)
      return found ? answer(found, body ?? {}, query) : fail(404, 'not_found')
    }
    this.on('GET', '/scenarios/*/forecast', one((found, _body, query) => ok({ data: this.scenarioView(found.adjustments, to(query)) })))
    this.on('PATCH', '/scenarios/*', one((found, body) => {
      const now = this.scenarioOf({ ...found, ...body })
      this.scenarios = this.scenarios.map((scenario) => (scenario === found ? now : scenario))
      return ok({ data: now })
    }))
    this.on('DELETE', '/scenarios/*', one((found) => {
      this.scenarios = this.scenarios.filter((scenario) => scenario !== found)
      return noContent()
    }))

    this.on('GET', '/calendar', ({ query }) => ok({ data: this.calendar(query.get('from')!, query.get('to')!) }))
    this.on('GET', '/calendar-feeds', () => ok({ data: this.feeds }))
    this.on('POST', '/calendar-feeds', ({ body }) => {
      if (this.feeds.length >= 10) return fail(409, 'feed_limit_reached')
      const made = data.feed({ ...(body as Partial<CalendarFeed>), id: this.makeOwnId(), created_at: `${this.today}T09:00:00Z` })
      this.feeds = [made, ...this.feeds]
      return { status: 201, body: { data: made, meta: { url: `http://localhost:8000/calendar/${made.id}-secret.ics` } } }
    })
    this.on('DELETE', '/calendar-feeds/*', (_request, [id]) => {
      if (!this.feeds.some((feed) => feed.id === id)) return fail(404, 'not_found')
      this.feeds = this.feeds.filter((feed) => feed.id !== id)
      return noContent()
    })
  }

  private once(key: string | undefined, answer: () => FakeResponse): FakeResponse {
    const before = this.kept.get(key ?? '')
    if (before) return before
    const now = answer()
    if (key) this.kept.set(key, now)
    return now
  }

  /** Nothing is there yet: a workspace on its first day. */
  startEmpty(): this {
    this.movements = []
    this.recorded = []
    this.scenarios = []
    this.accounts = []
    this.transactions = []
    this.projects = []
    this.goals = []
    this.inAccounts = 0
    this.plan('none')
    return this
  }

  /** Only these widgets, in this order. */
  showWidgets(widgets: { key: string; size: string }[]): this {
    for (const workspace of [shell.ids.personal, shell.ids.shop]) this.capabilities[workspace] = { ...this.capabilities[workspace]!, widgets }
    return this
  }

  private nextIncome(after: string, until: string): { on: string; title: string | null } | null {
    const found = this.movements.find((one) => one.group === 'income' && one.on > after && one.on <= until)
    return found ? { on: found.on, title: found.title } : null
  }

  safe(): SafeToSpend {
    const income = this.nextIncome(this.today, addMonths(this.today, 12))
    const monthEnd = addDays(`${addMonths(this.today, 1).slice(0, 7)}-01`, -1)
    const until = income ? { ...income, reason: 'income' as const } : { on: monthEnd, reason: 'month_end' as const, title: null }
    const out = this.movements.filter((one) => one.direction === 'out' && one.counts && one.on <= until.on)
    const sum = (list: ForecastMovement[]): number => list.reduce((total, one) => total + one.worth!.amount, 0)
    const groups = (['bills', 'card', 'gameya', 'loans', 'dues', 'goals', 'waiting'] as const).map((group) => ({ group, of: out.filter((one) => one.group === group) })).filter(({ of }) => of.length)
    const days = daysBetween(this.today, until.on) + (income ? 0 : 1)
    const amount = this.inAccounts - sum(out)
    return {
      amount: egp(amount), in_accounts: egp(this.inAccounts), goes_out: egp(sum(out)),
      groups: groups.map(({ group, of }) => ({ group, amount: egp(sum(of)), count: of.length })),
      until, days, per_day: egp(Math.max(0, Math.floor(amount / days))),
      waiting_income: this.movements.filter((one) => one.group === 'income' && one.counts && one.planned_on <= this.today).slice(0, 5), coming_up: this.movements.slice(0, 5), missing_currencies: this.missing,
    }
  }

  private balanceByDay(movements: ForecastMovement[], to: string): { on: string; balance: number }[] {
    const points: { on: string; balance: number }[] = []
    let balance = this.inAccounts
    for (let on = this.today; on <= to; on = addDays(on, 1)) {
      for (const one of movements) if (one.on === on) balance += signed(one)
      points.push({ on, balance })
    }
    return points
  }

  private lowestOf(points: { on: string; balance: number }[], to: string): Forecast['lowest'] {
    const least = points.reduce((low, point) => (point.balance < low.balance ? point : low))
    return { on: least.on, balance: egp(least.balance), next_income: this.nextIncome(least.on, to) }
  }

  forecast(to: string): Forecast {
    const points = this.balanceByDay(this.movements, to)
    const months = [...new Set(points.map((point) => point.on.slice(0, 7)))].map((month) => {
      const of = this.movements.filter((one) => one.on.startsWith(month) && one.on <= to && one.counts)
      const sum = (direction: 'in' | 'out'): number => of.filter((one) => one.direction === direction).reduce((total, one) => total + one.worth!.amount, 0)
      return { month, money_in: egp(sum('in')), money_out: egp(sum('out')), everyday: egp(0), balance: egp(points.findLast((point) => point.on.startsWith(month))!.balance) }
    })
    return { from: this.today, to, in_accounts: egp(this.inAccounts), points: points.map(({ on, balance }) => ({ on, balance: egp(balance) })), lowest: this.lowestOf(points, to), months, everyday: null, missing_currencies: this.missing }
  }

  scenarioView(adjustments: ScenarioAdjustment[], to: string): ScenarioView {
    const ignored: ScenarioIgnored = []
    let changed = [...this.movements]
    adjustments.forEach((one, index) => {
      const like = data.noorPays
      if (one.type === 'purchase') {
        if (one.on < this.today) ignored.push({ index, reason: 'day_passed' })
        else changed.push({ ...like, on: one.on, direction: 'out', worth: one.amount, counts: true })
      } else if (one.type === 'monthly') {
        for (let count = 0; count < 13; count += 1) changed.push({ ...like, on: addMonths(one.on, count), direction: one.direction, worth: one.amount, counts: true })
      } else if (!changed.some((movement) => movement.scheduled_item_id === one.item_id)) ignored.push({ index, reason: 'item_missing' })
      else if (!changed.some((movement) => movement.scheduled_item_id === one.item_id && movement.counts)) ignored.push({ index, reason: 'not_counted' })
      else if (one.type === 'leave_out') changed = changed.filter((movement) => movement.scheduled_item_id !== one.item_id)
      else changed = changed.map((movement) => (movement.scheduled_item_id === one.item_id && movement.on.slice(0, 7) >= one.from ? { ...movement, worth: one.amount } : movement))
    })
    const [before, after] = [this.balanceByDay(this.movements, to), this.balanceByDay(changed, to)]
    const [lowest, lowestAfter] = [this.lowestOf(before, to), this.lowestOf(after, to)]
    return {
      from: this.today, to, points: before.map(({ on, balance }, index) => ({ on, balance: egp(balance), with_changes: egp(after[index]!.balance) })), lowest, lowest_with_changes: lowestAfter,
      difference: { lowest: egp(lowestAfter.balance.amount - lowest.balance.amount), end: egp(after.at(-1)!.balance - before.at(-1)!.balance) }, everyday: null, ignored, missing_currencies: this.missing,
    }
  }

  private scenarioOf(scenario: Scenario): Scenario {
    const wanted = scenario.adjustments.flatMap((one) => ('item_id' in one ? [one.item_id] : []))
    const titles = new Map(this.movements.map((one) => [one.scheduled_item_id, one.title]))
    return { ...scenario, items: wanted.filter((id) => titles.has(id)).map((id) => ({ id, title: titles.get(id)! })) }
  }

  calendar(from: string, to: string): CalendarAnswer {
    const entries: CalendarEntry[] = [...this.recorded, ...this.movements.map((one) => ({ ...one, is_done: false }))].filter((one) => one.on >= from && one.on <= to)
    const still = (direction: 'in' | 'out') => egp(entries.filter((one) => one.direction === direction && one.counts && !one.is_done).reduce((sum, one) => sum + one.worth!.amount, 0))
    const days = [...new Set(entries.map((one) => one.on))].sort().map((on) => {
      const of = entries.filter((one) => one.on === on)
      return { on, entries: of.slice(0, 5), more: Math.max(0, of.length - 5) }
    })
    return { from, to, today: this.today, still_in: still('in'), still_out: still('out'), days, missing_currencies: this.missing }
  }
}
