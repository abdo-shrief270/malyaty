import type { ApiPage } from '~/types/api'
import type { Project } from '#layers/projects/app/types/projects'

/**
 * The names of the projects that have a budget: a budget knows only their ids. `nameOf()` is null until the answer is there, and
 * for one that is gone.
 */
export function useProjectNames(ids: () => string[]) {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  const { currentId } = useWorkspaces()
  const stillHere = useStillHere()
  const names = shallowRef<ReadonlyMap<string, string>>(new Map())
  const failed = ref(false)

  async function load(): Promise<void> {
    const missing = new Set(ids().filter((id) => !names.value.has(id)))
    if (!missing.size || !can('projects.view')) return
    const workspaceId = currentId.value
    failed.value = false
    try {
      let cursor: string | null = null
      do {
        const page: ApiPage<Project> = await api.get('/projects', { workspaceId, query: { cursor, limit: 100 } })
        if (!stillHere()) return
        names.value = new Map([...names.value, ...page.data.map((project) => [project.id, project.name] as const)])
        for (const project of page.data) missing.delete(project.id)
        cursor = page.meta.next_cursor
      } while (cursor && missing.size)
    } catch {
      failed.value = true
    }
  }
  watch(() => ids().join(), () => void load(), { immediate: true })

  const know = (project: { id: string; name: string }): void => void (names.value = new Map([...names.value, [project.id, project.name]]))
  return { nameOf: (id: string): string | null => names.value.get(id) ?? null, failed, know }
}
