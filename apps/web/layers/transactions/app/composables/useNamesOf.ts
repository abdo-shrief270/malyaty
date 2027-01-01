import type { ApiData } from '~/types/api'
import type { TagSummary } from '#layers/categories/app/types/categories'
import type { Contact, ContactSummary } from '#layers/contacts/app/types/contacts'

/**
 * The contact, the project, the cost center, the branch, the department and the tags that a template, a record or an address names by id
 * only, with their names, as the pickers want them. Null for one that is gone, which only a 404 says. One whose name the member may not see, or that did not answer,
 * is still there: it keeps its id, so that saving does not take it off.
 */
export function useNamesOf() {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  const { t } = useI18n()

  async function nameOf(path: string, permission: string, id: string | null | undefined): Promise<{ id: string; name: string } | null> {
    if (!id) return null
    const unnamed = { id, name: t('transactions.form.no_name') }
    if (!can(permission)) return unnamed
    try {
      const { data } = await api.get<ApiData<Contact | TagSummary>>(`${path}/${encodeURIComponent(id)}`)
      return { id: data.id, name: data.name }
    } catch (cause) {
      return isGone(cause) ? null : unnamed
    }
  }

  /** Of what has one list and no address of its own. */
  async function nameIn(path: string, permission: string, id: string | null | undefined): Promise<{ id: string; name: string } | null> {
    if (!id) return null
    const unnamed = { id, name: t('transactions.form.no_name') }
    const all = can(permission) ? await api.get<ApiData<{ id: string; name: string }[]>>(path).catch(() => null) : null
    return all?.data.find((one) => one.id === id) ?? unnamed
  }

  const contact = (id: string | null | undefined): Promise<ContactSummary | null> => nameOf('/contacts', 'contacts.view', id)
  const tag = (id: string | null | undefined): Promise<TagSummary | null> => nameOf('/tags', 'categories.view', id)
  const project = (id: string | null | undefined) => nameOf('/projects', 'projects.view', id)
  const costCenter = (id: string | null | undefined) => nameOf('/cost-centers', 'cost_centers.view', id)
  const branch = (id: string | null | undefined) => nameIn('/branches', 'branches.view', id)
  const department = (id: string | null | undefined) => nameIn('/departments', 'departments.view', id)
  const tags = async (ids: string[] = []): Promise<TagSummary[]> => (await Promise.all(ids.map(tag))).filter((item) => item !== null)

  return { contact, tag, tags, project, costCenter, branch, department }
}
