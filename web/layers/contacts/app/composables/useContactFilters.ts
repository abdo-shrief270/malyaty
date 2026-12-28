import { noContactFilter, noDueFilter, type ContactFilter, type DueFilter } from '../utils/contacts'

export const useContactFilter = () => useState<ContactFilter>('contacts:filter', noContactFilter)
export const useDueFilter = () => useState<DueFilter>('contacts:due-filter', noDueFilter)

/** What empties them, for registerStateReset() in the layer's plugin. */
export function useContactFiltersReset(): () => void {
  const [contacts, dues] = [useContactFilter(), useDueFilter()]
  return () => {
    contacts.value = noContactFilter()
    dues.value = noDueFilter()
  }
}

/**
 * Keeps the filters of a list while somebody opens a record from it and comes back, and forgets them when they go
 * anywhere else. In the setup of the list's page.
 */
export function useKeptFilter(forget: () => void): void {
  onBeforeRouteLeave((to) => {
    if (!/^\/app\/(contacts|dues)(\/|$)/.test(barePath(to.path))) forget()
  })
}
