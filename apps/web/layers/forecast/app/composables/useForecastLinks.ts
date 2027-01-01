import type { ForecastMovement } from '../types/forecast'

type Named = Pick<ForecastMovement, 'title' | 'kind' | 'direction' | 'contact' | 'record' | 'scheduled_item_id'>

const icons: Record<string, string> = {
  variable_bill: 'plug',
  subscription: 'calendar-clock',
  recurring_expense: 'house',
  loan: 'landmark',
  installment: 'credit-card',
  card_installment: 'credit-card',
  card_statement: 'credit-card',
  gameya: 'users',
  goal: 'target',
  invoice: 'file-text',
}

/** What a movement is called, its icon, and where its own page is. Kinds and records nobody here knows have a name and no link. */
export function useForecastLinks() {
  const { t, te } = useI18n()
  const localePath = useLocalePath()
  const { can } = useCapabilities()

  function nameOf({ title, kind, contact, direction, record }: Named): string {
    if (title) return title
    // Who it is from says more than "invoice".
    if (contact && record.type === 'due') return contact.name
    if (te(`forecast.kinds.${kind}`)) return t(`forecast.kinds.${kind}`)
    return contact?.name ?? t(`forecast.kinds.${direction}`)
  }

  const iconOf = ({ kind, direction, record }: Named): string => (direction === 'in' ? 'arrow-down-left' : (icons[kind] ?? (record.type === 'due' ? 'handshake' : 'arrow-up-right')))

  function pathOf({ record, scheduled_item_id: item }: Named): string | null {
    const at = (permission: string, path: string): string | null => (can(permission) ? localePath(path) : null)
    switch (record.type) {
      case 'scheduled_occurrence': return item ? at('scheduled.view', `/app/scheduled/${item}`) : null
      case 'transaction': return at('transactions.view', `/app/transactions/${record.id}`)
      case 'due': return at('dues.view', `/app/dues/${record.id}`)
      case 'goal': return at('goals.view', `/app/goals/${record.id}`)
      case 'credit_card': return at('credit_cards.view', `/app/cards/${record.id}`)
      default: return null
    }
  }

  return { nameOf, iconOf, pathOf }
}
