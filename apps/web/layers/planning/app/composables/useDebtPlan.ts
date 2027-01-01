import type { ApiData } from '~/types/api'
import type { DebtMethod, DebtPlan } from '../types/debts'

/** As long as somebody types. */
const TYPING = 350
/** More is no month's money, and the API refuses it. */
const MOST = 999_999_999_999_999

/**
 * The debt plan, with the two answers it is worked out from. The API keeps neither, so they are remembered on this device, for this
 * person and workspace.
 */
export function useDebtPlan() {
  const api = useWorkspaceApi()
  const { user } = useSession()
  const { currentId } = useWorkspaces()
  const { can } = useCapabilities()
  const place = `debts:${user.value?.id}:${currentId.value}`

  function remembered(): { method: DebtMethod; extra: number | null } {
    try {
      const { method, extra } = JSON.parse(window.localStorage.getItem(place) ?? '{}') as { method?: unknown; extra?: unknown }
      return { method: method === 'snowball' ? 'snowball' : 'avalanche', extra: Number.isSafeInteger(extra) && (extra as number) > 0 ? (extra as number) : null }
    } catch {
      return { method: 'avalanche', extra: null }
    }
  }
  /** `extra` in minor units of the base currency. An empty field is nothing extra. */
  const answers = reactive(import.meta.client ? remembered() : { method: 'avalanche' as DebtMethod, extra: null as number | null })
  const isInvalid = ref(false)
  const isTooMuch = computed(() => (answers.extra ?? 0) > MOST)

  const canView = computed(() => can('planning.view'))
  const plan = useRecord<DebtPlan | null>(async () => (canView.value ? (await api.get<ApiData<DebtPlan>>('/debt-plan', { query: { method: answers.method, extra: answers.extra ?? 0 } })).data : null))

  let timer: ReturnType<typeof setTimeout> | undefined
  function ask(wait: number): void {
    clearTimeout(timer)
    timer = setTimeout(() => {
      if (isInvalid.value || isTooMuch.value) return
      try {
        window.localStorage.setItem(place, JSON.stringify(answers))
      } catch {
        // Storage is blocked (private mode): it is typed again on the next visit.
      }
      void plan.load()
    }, wait)
  }
  // An empty field after something that is no amount is nothing extra again.
  watch([() => answers.extra, isInvalid], () => ask(TYPING))
  watch(() => answers.method, () => ask(0))
  onScopeDispose(() => clearTimeout(timer))

  return { answers, isInvalid, isTooMuch, canView, ...plan }
}
