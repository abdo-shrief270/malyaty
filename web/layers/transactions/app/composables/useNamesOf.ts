import type { ApiData } from '~/types/api'
import type { TagSummary } from '#layers/categories/app/types/categories'
import type { Contact, ContactSummary } from '#layers/contacts/app/types/contacts'

/**
 * The contact and the tags somebody's template or an address names by id only, with their names, as the pickers want
 * them. Null for one that is gone, that the member may not see, or that did not answer: the person chooses again.
 */
export function useNamesOf() {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()

  async function contact(id: string | null | undefined): Promise<ContactSummary | null> {
    if (!id || !can('contacts.view')) return null
    const found = await api.get<ApiData<Contact>>(`/contacts/${encodeURIComponent(id)}`).catch(() => null)
    return found && { id: found.data.id, name: found.data.name }
  }

  async function tag(id: string | null | undefined): Promise<TagSummary | null> {
    if (!id || !can('categories.view')) return null
    const found = await api.get<ApiData<TagSummary>>(`/tags/${encodeURIComponent(id)}`).catch(() => null)
    return found && { id: found.data.id, name: found.data.name }
  }

  const tags = async (ids: string[] = []): Promise<TagSummary[]> => (await Promise.all(ids.map(tag))).filter((item) => item !== null)

  return { contact, tag, tags }
}
