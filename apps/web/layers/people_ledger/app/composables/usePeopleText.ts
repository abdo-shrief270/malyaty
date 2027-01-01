import type { DueDirection } from '#layers/contacts/app/types/contacts'
import type { Money } from '~/types/api'
import type { BalanceSide, OpenDue, PersonBalance } from '../types/people'

/** One person in one of the two lists: what is open with them in that direction. */
export interface PersonSide {
  person: PersonBalance['contact']
  direction: DueDirection
  side: BalanceSide
}

/** The story behind an open amount in one line, the same in the lists and in the widget. */
export function usePeopleText() {
  const { t, locale } = useI18n()
  const labels = useLabels()
  const { counted } = useWorkText()

  /** The currency stands beside the amount that is left: with only one of them the story does without. */
  function inStory(money: Money, currency: string | null): string {
    if (money.currency !== currency) return isolate(formatMoney(money.amount, money.currency, locale.value))
    const { sign, number } = moneyParts(money.amount, money.currency, locale.value)
    return isolate(sign + number)
  }

  const ofLoan = (direction: DueDirection, amount: Money, settled: Money, only: string | null): string => {
    const words = `people.story.${direction === 'receivable' ? 'lent' : 'borrowed'}`
    return t(settled.amount ? `${words}_part` : words, { amount: inStory(amount, only), paid: inStory(settled, only) })
  }
  const ofOther = (due: OpenDue, only: string | null): string =>
    due.settled.amount ? t('people.story.other_part', { title: isolate(due.title), paid: inStory(due.settled, only) }) : isolate(due.title)

  function storyOf({ direction, side }: PersonSide): string {
    const [first, ...others] = side.amounts
    const only = first && !others.length ? first.remaining.currency : null
    // Several loans read as one, but only when these are all there is.
    if (first && only && side.count === side.dues.length && side.dues.every((due) => due.kind === 'loan')) return ofLoan(direction, first.amount, first.settled, only)
    const named = side.dues.slice(0, side.count > 2 ? 1 : 2).map((due) => (due.kind === 'loan' ? ofLoan(direction, due.amount, due.settled, only) : ofOther(due, only)))
    const more = side.count - named.length
    return labels.list(more > 0 ? [...named, counted('people.story.more', more)] : named)
  }

  const dayOf = ({ side }: PersonSide): string | null => (side.due_on ? t(side.is_overdue ? 'people.was_by' : 'people.by', { date: formatDate(side.due_on, locale.value) }) : null)

  return { storyOf, dayOf }
}
