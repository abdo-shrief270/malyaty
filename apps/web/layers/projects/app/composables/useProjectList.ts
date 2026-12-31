import type { ApiPage } from '~/types/api'
import type { Project, ProjectStatus } from '../types/projects'

export interface ProjectQuery {
  status?: readonly ProjectStatus[]
  contact_id?: string
  search?: string
}

/** The projects of the workspace, newest first, page by page. It starts over when the query changes. */
export function useProjectList(query: () => ProjectQuery) {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  const text = computed(() => JSON.stringify(query()))
  return withQuietReload(
    useCursorList<Project>(
      (cursor) => {
        if (!can('projects.view')) return Promise.resolve({ data: [], meta: { next_cursor: null } })
        const { status, ...filter } = query()
        return api.get<ApiPage<Project>>('/projects', { query: { cursor, limit: 24, filter: { ...filter, status: status?.join(',') || undefined } } })
      },
      { watch: [text] },
    ),
  )
}
