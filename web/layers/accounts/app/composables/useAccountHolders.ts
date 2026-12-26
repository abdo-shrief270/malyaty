import type { ApiPage, Member } from '~/types/api'

/**
 * Who can hold a custody: the active members of the workspace (GET /members, `tenancy.view`). Who may not see them is
 * offered only themselves. Loaded when reload() is called.
 */
export function useAccountHolders() {
  const api = useWorkspaceApi()
  const { currentId } = useWorkspaces()
  const { can } = useCapabilities()
  const { user } = useSession()

  const onlySelf = computed(() => !can('tenancy.view'))
  const load = useLoad(
    async (): Promise<{ value: string; label: string }[]> => {
      if (onlySelf.value) return user.value ? [{ value: user.value.id, label: user.value.name }] : []
      const workspaceId = currentId.value
      const members: Member[] = []
      let cursor: string | null = null
      do {
        const page: ApiPage<Member> = await api.get<ApiPage<Member>>('/members', { workspaceId, query: { cursor, limit: 100, filter: { status: 'active' } } })
        members.push(...page.data)
        cursor = page.meta.next_cursor
      } while (cursor)
      return members.flatMap((member) => (member.user && member.status === 'active' ? [{ value: member.user.id, label: member.user.name }] : []))
    },
    { immediate: false },
  )
  return { ...load, onlySelf }
}
