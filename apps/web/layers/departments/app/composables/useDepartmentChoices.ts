import type { ApiData } from '~/types/api'
import type { Department } from '../types/departments'

/** All departments, archived ones too, for a field to choose one and for the names of records. Nothing for who may not see them. */
export function useDepartmentChoices() {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  return useLoad<Department[]>(async () => (can('departments.view') ? (await api.get<ApiData<Department[]>>('/departments')).data : []))
}
