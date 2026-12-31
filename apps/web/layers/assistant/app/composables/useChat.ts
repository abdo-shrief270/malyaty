import type { ApiData } from '~/types/api'
import type { AssistantAction, AssistantConversation } from '../types/assistant'

/**
 * One chat with Claude (packages/contracts/openapi/assistant.yaml). A text is sent, and the chat is asked for again until
 * the answer is there. Claude only prepares: confirm() is what does something, and is called for a tap on the card alone.
 */
export function useChat() {
  const api = useWorkspaceApi()
  const claude = useClaude()
  const capabilities = useCapabilities()
  const isHere = useStillHere()
  const describe = useApiErrorMessage()
  const once = createOnceKey()

  const chat = shallowRef<AssistantConversation | null>(null)
  const isLoading = ref(false)
  const loadError = shallowRef<unknown>(null)
  /** The text on its way, shown at once. */
  const sending = ref<string | null>(null)
  const failure = ref<string | null>(null)
  const isFull = ref(false)
  /** The plan has no messages left this month: when they start again, or an empty text. */
  const usedUpUntil = ref<string | null>(null)
  /** Asking whether the answer is there failed several times. */
  const isLost = ref(false)
  /** The card that is being decided. */
  const deciding = ref<string | null>(null)
  /** What to say under a card, by its id. */
  const cardNotes = ref<Record<string, string>>({})

  // Only the newest chat that was opened may write here.
  let opened = 0
  let timer: ReturnType<typeof setTimeout> | undefined
  onScopeDispose(() => {
    opened += 1
    clearTimeout(timer)
  })

  const last = computed(() => chat.value?.messages.at(-1) ?? null)
  const isThinking = computed(() => sending.value !== null || last.value?.status === 'thinking')
  /** The cards that wait for the member. */
  const hasOpenCard = computed(() => !!chat.value?.messages.some((message) => message.actions.some((action) => action.status === 'proposed')))

  const read = async (id: string): Promise<AssistantConversation> => (await api.get<ApiData<AssistantConversation>>(`/assistant/conversations/${id}`)).data

  function show(next: AssistantConversation): void {
    chat.value = next
    isLost.value = false
    clearTimeout(timer)
    if (next.messages.at(-1)?.status === 'thinking') wait(next.id, 0, 0)
  }

  function wait(id: string, asked: number, failed: number): void {
    const asOf = opened
    timer = setTimeout(async () => {
      let next: AssistantConversation | null = null
      try {
        next = await read(id)
      } catch {
        failed += 1
      }
      if (asOf !== opened || !isHere()) return
      if (next) {
        chat.value = next
        failed = 0
        const answer = next.messages.at(-1)
        // Stopped for everybody before it could answer.
        if (answer?.error === 'paused') void claude.load(true)
        if (answer?.status !== 'thinking') return
      }
      if (failed >= 4 || asked >= MOST_QUESTIONS) isLost.value = true
      else wait(id, asked + 1, failed)
    }, waitBeforeAsking(asked))
  }

  function clear(): void {
    opened += 1
    clearTimeout(timer)
    chat.value = null
    loadError.value = null
    isLoading.value = false
    sending.value = null
    failure.value = null
    isFull.value = false
    isLost.value = false
    cardNotes.value = {}
  }

  async function open(id: string): Promise<void> {
    clear()
    const asOf = opened
    isLoading.value = true
    try {
      const found = await read(id)
      if (asOf === opened) show(found)
    } catch (cause) {
      if (asOf === opened) loadError.value = cause
    } finally {
      if (asOf === opened) isLoading.value = false
    }
  }

  /** The chat as it is now, without taking it off the screen. */
  async function refresh(): Promise<void> {
    const id = chat.value?.id
    const asOf = opened
    if (!id) return
    try {
      const found = await read(id)
      if (asOf === opened) show(found)
    } catch {
      if (asOf === opened) isLost.value = true
    }
  }

  /** False when it was not sent: the words are still the member's to send. */
  async function send(text: string): Promise<boolean> {
    if (isThinking.value) return false
    const asOf = opened
    const path = chat.value ? `/assistant/conversations/${chat.value.id}/messages` : '/assistant/conversations'
    const body = { text }
    sending.value = text
    failure.value = null
    try {
      const { data } = await api.post<ApiData<AssistantConversation>>(path, body, { headers: { 'Idempotency-Key': once.keyFor([path, body]) } })
      once.renew()
      if (asOf === opened) show(data)
      return true
    } catch (cause) {
      if (asOf !== opened) return false
      if (isApiError(cause) && cause.code === 'ai_consent_required') claude.forget()
      else if (isApiError(cause) && cause.code === 'ai_paused') claude.pause()
      else if (isApiError(cause) && cause.code === 'quota_exceeded') usedUpUntil.value = String(cause.details.resets_on ?? '')
      else {
        if (isApiError(cause) && cause.code === 'conversation_full') isFull.value = true
        failure.value = describe(cause)
        // Another tab wrote in it.
        if (isApiError(cause) && cause.code === 'assistant_busy') void refresh()
      }
      return false
    } finally {
      if (asOf === opened) sending.value = null
    }
  }

  function put(changed: AssistantAction): void {
    if (!chat.value) return
    chat.value = {
      ...chat.value,
      messages: chat.value.messages.map((message) => ({ ...message, actions: message.actions.map((action) => (action.id === changed.id ? changed : action)) })),
    }
  }

  async function decide(action: AssistantAction, answer: 'confirm' | 'dismiss'): Promise<void> {
    if (deciding.value) return
    const asOf = opened
    deciding.value = action.id
    const { [action.id]: _before, ...others } = cardNotes.value
    cardNotes.value = others
    try {
      const { data } = await api.post<ApiData<AssistantAction>>(`/assistant/actions/${action.id}/${answer}`)
      if (!isHere()) return
      if (asOf === opened) put(data)
      if (answer === 'confirm') {
        // The lists the other pages share are of before.
        resetLayerState('workspace')
        void capabilities.refresh({ fresh: true })
      }
    } catch (cause) {
      if (asOf !== opened) return
      cardNotes.value = { ...cardNotes.value, [action.id]: describe(cause) }
      // The card says something else now, or is closed.
      if (isApiError(cause) && cause.status === 409) await refresh()
    } finally {
      deciding.value = null
    }
  }

  return {
    chat, last, isLoading, loadError, sending, isThinking, hasOpenCard, failure, isFull, usedUpUntil, isLost, deciding, cardNotes,
    open, clear, refresh, send,
    confirm: (action: AssistantAction) => decide(action, 'confirm'),
    dismiss: (action: AssistantAction) => decide(action, 'dismiss'),
  }
}
