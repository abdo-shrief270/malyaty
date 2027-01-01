import type { ApiData } from '~/types/api'
import type { Branch } from '../types/branches'

/** All branches, archived ones too, for a field to choose one and for the names of records. Nothing for who may not see them. */
export function useBranchChoices() {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  return useLoad<Branch[]>(async () => (can('branches.view') ? (await api.get<ApiData<Branch[]>>('/branches')).data : []))
}
