import type { ApiPage, Member } from '~/types/api'

export interface WorkspacePerson {
  id: string
  name: string
  isMe: boolean
}

/** The active members of the workspace by user, for who may see them (`tenancy.view`); nobody otherwise. */
export function useWorkspacePeople() {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  const { currentId } = useWorkspaces()
  const canSee = computed(() => can('tenancy.view'))

  const people = useLoad<WorkspacePerson[]>(
    async () => {
      if (!canSee.value) return []
      const found: WorkspacePerson[] = []
      const workspaceId = currentId.value
      let cursor: string | null = null
      do {
        const page: ApiPage<Member> = await api.get('/members', { workspaceId, query: { cursor, limit: 100, filter: { status: 'active' } } })
        for (const { user, is_me: isMe } of page.data) if (user) found.push({ id: user.id, name: user.name, isMe })
        cursor = page.meta.next_cursor
      } while (cursor)
      return found
    },
    { immediate: false },
  )

  return { ...people, canSee }
}
