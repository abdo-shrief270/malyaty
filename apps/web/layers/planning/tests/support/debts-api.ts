import type { DebtMethod, DebtPlan } from '#layers/planning/app/types/debts'
import { fail, ok } from '../../../../tests/support/fake-api'
import { PlannedApi } from '../../../forecast/tests/support/planned-api'
import * as data from '../fixtures/debts'

export const debtKeys = ['planning.view', 'credit_cards.view', 'scheduled.view', 'dues.view', 'accounts.view', 'transactions.view']

/** `GET /debt-plan`, which needs `planning.view` and has what it is asked with in its answer. */
export class DebtsApi extends PlannedApi {
  planFor: (method: DebtMethod, extra: number) => DebtPlan = data.planOf

  constructor(keys: string[] = debtKeys) {
    super(keys)
    if (keys.includes('planning.view')) this.extend({ nav: [{ key: 'debts', route: '/app/debts', icon: 'flag' }] })
    this.on('GET', '/debt-plan', ({ query }) => {
      if (!keys.includes('planning.view')) return fail(403, 'forbidden')
      const [method, extra] = [query.get('method') ?? 'avalanche', Number(query.get('extra') ?? 0)]
      if (!['avalanche', 'snowball'].includes(method) || !Number.isInteger(extra) || extra < 0) return fail(422, 'validation_failed', { extra: ['API message for extra'] })
      return ok({ data: this.planFor(method as DebtMethod, extra) })
    })
  }

  /** This answer, whatever is asked. */
  always(changes: Partial<DebtPlan>): this {
    this.planFor = (method, extra) => ({ ...data.planOf(method, extra), ...changes })
    return this
  }
}
