import type { DueDirection } from '#layers/contacts/app/types/contacts'
import type { PersonSide } from '../composables/usePeopleText'
import type { PersonBalance } from '../types/people'

/** A person who owes and is owed is in both lists. */
export const sidesOf = ({ contact, receivable, payable }: PersonBalance): PersonSide[] =>
  ([['receivable', receivable], ['payable', payable]] as const).flatMap(([direction, side]) => (side ? [{ person: contact, direction: direction as DueDirection, side }] : []))
