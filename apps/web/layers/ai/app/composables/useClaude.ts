import type { ApiData } from '~/types/api'
import type { AiConsent } from '../types/ai'

/**
 * Which text `claude.consent.*` is: the `consent_version` of the API. Raise it together with the words. A page that was open
 * while a newer text came does not have it, and nobody agrees to what they did not read.
 */
export const CLAUDE_TEXT_VERSION = 2

let loading: Promise<void> | null = null
// Counts the changes of user: an answer for the user before is not kept.
let users = 0

const useClaudeState = () => useState<AiConsent | null>('claude:consent', () => null)

/** What empties the state, for registerStateReset() in the layer's plugin. */
export function useClaudeReset(): (change: 'user' | 'workspace') => void {
  const consent = useClaudeState()
  return (change) => {
    if (change !== 'user') return
    users += 1
    loading = null
    consent.value = null
  }
}

/**
 * Whether Claude can be used here, and whether this user agreed that it reads what they write (GET /me/ai). It belongs to
 * the user, not to a workspace. Nothing that needs Claude is shown before `isAvailable`, and nothing is sent to it before
 * `hasAgreed`; the API holds to both by itself. While `isPaused` it answers nobody: show <ClaudePaused> in its place.
 *
 *   const claude = useClaude()
 *   onMounted(claude.load)
 */
export function useClaude() {
  const nuxtApp = useNuxtApp()
  // At the time of the call: the layer's plugin asks for this composable before the API client is there.
  const api = () => nuxtApp.runWithContext(() => useApi()) as ReturnType<typeof useApi>
  const consent = useClaudeState()

  const isLoaded = computed(() => consent.value !== null)
  const isAvailable = computed(() => consent.value?.is_available === true)
  const isPaused = computed(() => isAvailable.value && consent.value?.is_paused === true)
  const hasAgreed = computed(() => consent.value?.has_agreed === true)
  /** To an older text only: what Claude gets has changed since, and their chats are still there. */
  const agreedBefore = computed(() => consent.value?.agreed_before === true && !hasAgreed.value)
  const isTextKnown = computed(() => (consent.value?.version ?? 0) <= CLAUDE_TEXT_VERSION)

  /**
   * Does not throw. Without an answer Claude counts as not available: everything has another way. A pause may be over, so
   * that is asked again each time.
   */
  function load(force = false): Promise<void> {
    if (consent.value && !consent.value.is_paused && !force) return Promise.resolve()
    const asOf = users
    return (loading ??= api()
      .get<ApiData<AiConsent>>('/me/ai')
      .then(({ data }) => {
        if (asOf === users) consent.value = data
      })
      .catch(() => undefined)
      .finally(() => {
        if (asOf === users) loading = null
      }))
  }

  async function agree(): Promise<void> {
    if (!consent.value) await load()
    try {
      const { data } = await api().put<ApiData<AiConsent>>('/me/ai/consent', { version: consent.value?.version })
      consent.value = data
    } catch (cause) {
      // There is a newer text.
      if (isApiError(cause) && cause.status === 409) await load(true)
      throw cause
    }
  }

  /** Takes it back, which deletes every chat of the user. */
  async function withdraw(): Promise<void> {
    const { data } = await api().delete<ApiData<AiConsent>>('/me/ai/consent')
    consent.value = data
  }

  /** The API says that the user has not agreed (any more, or not to the current text). */
  function forget(): void {
    if (consent.value) consent.value = { ...consent.value, has_agreed: false }
  }

  /** A question answered `ai_paused`. */
  function pause(): void {
    if (consent.value) consent.value = { ...consent.value, is_paused: true }
  }

  return { consent, isLoaded, isAvailable, isPaused, hasAgreed, agreedBefore, isTextKnown, load, agree, withdraw, forget, pause }
}
