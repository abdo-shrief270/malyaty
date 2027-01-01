<script setup lang="ts">
import type { AssistantMessage, AssistantWords } from '../../types/assistant'

// The chat with Claude (docs/01-architecture.md section 15). It answers from the member's data and prepares what they ask for;
// each card is saved with one tap, by the API, with the member's own permissions. What Claude writes is shown as text.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const router = useRouter()
const { can, capabilities } = useCapabilities()
const claude = useClaude()
const waiting = useAssistantDraft()
const talk = useChat()
// An admin who acts as the user sees none of it, and agrees to nothing for them: the API refuses both.
const { state: support } = useImpersonation()
const { chat, last, sending, isThinking, usedUpUntil } = talk

useHead({ title: () => t('assistant.title') })

const text = ref('')
const photo = shallowRef<File | null>(null)
/** What was written before the agreement. */
const held = shallowRef<AssistantWords | null>(null)
/** Words and a photo that are not sent: when Claude or the whole chat is stopped they stay, and leaving asks first. */
const unsent = computed(() => text.value.trim() || held.value?.text || undefined)
const unsentPhoto = computed(() => photo.value ?? held.value?.photo ?? undefined)
const guard = useUnsavedGuard(() => unsent.value !== undefined || unsentPhoto.value !== undefined)
const isReady = ref(claude.isLoaded.value)
const chatsOpen = ref(false)
const box = useTemplateRef<{ focus: () => void }>('box')

/** Who plans their spending is asked about the plan. */
const hasBudget = computed(() => can('budgets.view') && capabilities.value?.workspace.budget_mode !== 'none')
/** Never more than four. What can be spent is asked more often than an account is added. */
const starters = computed(() => ['spent', hasBudget.value ? 'budget' : 'food', 'owed', can('forecast.view') ? 'left' : 'account'] as const)
const messages = computed(() => chat.value?.messages ?? [])
const isEmpty = computed(() => !messages.value.length && sending.value === null)
// Agreed before, and taken back in another tab: the chats are gone then as well.
const asksFirst = computed(() => claude.isAvailable.value && !claude.hasAgreed.value && !claude.isPaused.value)
/** Stopped for everybody: earlier chats can be read, and their cards still work. */
const isPaused = claude.isPaused

// --- which chat: `?chat=` ---------------------------------------------------------------------------------------------
const wanted = computed(() => (typeof route.query.chat === 'string' ? route.query.chat : null))
watch(wanted, (id) => {
  if (id === (chat.value?.id ?? null)) return
  if (id) void talk.open(id)
  else talk.clear()
})
const go = (id: string | null) => router.push({ path: localePath('/app/assistant'), query: id ? { chat: id } : {} })
async function startNew(): Promise<void> {
  if (wanted.value) await go(null)
  else talk.clear()
  await nextTick()
  box.value?.focus()
}

onMounted(async () => {
  await claude.load()
  isReady.value = true
  if (support.value.active) return
  if (wanted.value && claude.hasAgreed.value) await talk.open(wanted.value)
  const words = waiting.value
  waiting.value = null
  if (words) await send(words.text, words.photo)
})

// --- writing ------------------------------------------------------------------------------------------------------------
async function send(words: string, picture: File | null = null): Promise<void> {
  if (isPaused.value) {
    text.value = words
    photo.value = picture
    return
  }
  if (!claude.hasAgreed.value) {
    held.value = { text: words, photo: picture }
    return
  }
  held.value = null
  const isSent = await talk.send(words, picture)
  if (isSent) {
    // The address of the chat, for the way back from "Open".
    if (chat.value && wanted.value !== chat.value.id) await router.replace({ query: { chat: chat.value.id } })
  } else if (!claude.hasAgreed.value) held.value = { text: words, photo: picture }
  // Whatever was typed meanwhile is worth more than what was not sent.
  else if (!usedUpUntil.value && !text.value && !photo.value) {
    text.value = words
    photo.value = picture
  }
}
/** What is in the box. A suggestion leaves it there. */
function sendBox(words: string, picture: File | null): Promise<void> {
  text.value = ''
  photo.value = null
  return send(words, picture)
}
// Not an event of the card that asks: it is gone by then.
watch(claude.hasAgreed, async (agreed) => {
  if (!agreed || !isReady.value) return
  if (wanted.value && !chat.value) await talk.open(wanted.value)
  if (held.value) return send(held.value.text, held.value.photo)
  await nextTick()
  box.value?.focus()
})
function onRefused(): void {
  // That was the answer about what was written.
  held.value = null
  void navigateTo(localePath('/app'))
}
const asked = computed(() => messages.value.findLast((message) => message.role === 'user'))
const isAskingAgain = ref(false)
async function askAgain({ id, content, has_photo }: AssistantMessage): Promise<void> {
  if (isAskingAgain.value) return
  isAskingAgain.value = true
  const from = chat.value?.id
  try {
    const picture = has_photo ? await talk.photoOf(id) : null
    if (chat.value?.id === from) await send(content, picture)
  } catch {
    // The photo says so itself, where it should be.
  } finally {
    isAskingAgain.value = false
  }
}

const placeholder = computed(() => t(talk.hasOpenCard.value ? 'assistant.placeholder_card' : 'assistant.placeholder'))
const limitText = computed(() => (usedUpUntil.value ? t('assistant.limit.resets', { date: formatDate(usedUpUntil.value, locale.value) }) : t('assistant.limit.text')))

// --- the end of the chat stays in sight -----------------------------------------------------------------------------------
const end = useTemplateRef<HTMLElement>('end')
watch([() => messages.value.length, () => last.value?.status, sending], async () => {
  await nextTick()
  end.value?.scrollIntoView?.({ block: 'end' })
})

function onDeleted(id: string): void {
  if (chat.value?.id === id) void startNew()
}
</script>

<template>
  <div class="flex min-h-[calc(100dvh-8rem)] flex-col lg:min-h-[calc(100dvh-3.5rem)]" data-testid="assistant">
    <UiPageHeader :title="t('assistant.title')" class="!mb-3 flex-nowrap">
      <template v-if="claude.hasAgreed.value && !support.active" #actions>
        <UiButton variant="secondary" icon="list" data-testid="earlier-chats" @click="chatsOpen = true"><span class="max-sm:sr-only">{{ t('assistant.chats.title') }}</span></UiButton>
        <UiButton v-if="!isPaused" variant="soft" icon="plus" data-testid="new-chat" @click="startNew"><span class="max-sm:sr-only">{{ t('assistant.new') }}</span></UiButton>
      </template>
    </UiPageHeader>

    <ClaudeSupport v-if="support.active" class="mx-auto w-full max-w-[640px]" />
    <UiSkeleton v-else-if="!isReady || talk.isLoading.value" shape="card" class="mx-auto w-full max-w-[640px]" />
    <UiErrorState v-else-if="!claude.isLoaded.value" @retry="claude.load(true)" />
    <UiEmptyState v-else-if="!claude.isAvailable.value" :message="t('claude.settings.unavailable')" data-testid="assistant-unavailable" />
    <div v-else-if="asksFirst" class="mx-auto flex w-full max-w-[640px] flex-col gap-3.5">
      <ClaudeBubble v-if="held" :text="held.text"><AssistantPhoto v-if="held.photo" :load="() => held!.photo!" /></ClaudeBubble>
      <ClaudeConsent :agree-label="t(held ? 'assistant.agree_send' : 'assistant.agree')" :refuse-label="t('assistant.not_now')" @refused="onRefused" />
    </div>
    <UiErrorState v-else-if="talk.loadError.value" :error="talk.loadError.value" class="mx-auto w-full max-w-[640px]" @retry="wanted && talk.open(wanted)" />

    <div v-else class="mx-auto flex w-full max-w-[640px] flex-1 flex-col">
      <div v-if="isEmpty && usedUpUntil === null && !isPaused" class="flex flex-col gap-4 pt-2" data-testid="assistant-empty">
        <div class="flex flex-col gap-1">
          <p class="text-section">{{ t('assistant.empty.title') }}</p>
          <p class="text-body text-muted">{{ t('assistant.empty.text') }}</p>
        </div>
        <div class="flex flex-col items-start gap-2.5">
          <UiButton v-for="starter in starters" :key="starter" variant="soft" class="text-start" :data-testid="`starter-${starter}`" @click="send(t(`assistant.starters.${starter}`))">{{ t(`assistant.starters.${starter}`) }}</UiButton>
        </div>
      </div>

      <div class="flex flex-1 flex-col gap-3.5 py-3" :class="{ 'justify-end': !(isEmpty && isPaused) }" role="log" :aria-label="t('assistant.title')">
        <template v-for="message in messages" :key="message.id">
          <ClaudeBubble v-if="message.role === 'user'" :text="message.content"><AssistantPhoto v-if="message.has_photo" :load="() => talk.photoOf(message.id)" /></ClaudeBubble>
          <template v-else>
            <p v-if="message.content" class="max-w-[520px] text-body break-words whitespace-pre-wrap" dir="auto" data-testid="answer">{{ message.content }}</p>
            <AssistantFigure v-if="message.figure" :figure="message.figure" />
            <AssistantReport v-if="message.content" :about="{ message_id: message.id }" />
            <AssistantCard
              v-for="action in message.actions"
              :key="action.id"
              :action="action"
              :pending="talk.deciding.value === action.id"
              :disabled="talk.deciding.value !== null || isThinking || talk.isLost.value"
              :note="talk.cardNotes.value[action.id]"
              @confirm="talk.confirm(action)"
              @dismiss="talk.dismiss(action)"
            />
            <div v-if="message.status === 'failed'" class="flex flex-col items-start gap-2" data-testid="answer-failed">
              <UiNotice kind="attention">{{ t(failedKey(message.error)) }}</UiNotice>
              <template v-if="message === last && !isPaused">
                <UiButton v-if="message.error === 'too_long'" variant="secondary" size="sm" @click="startNew">{{ t('assistant.new') }}</UiButton>
                <UiButton v-else-if="message.error !== 'refused' && message.error !== 'paused' && asked && (asked.content || asked.has_photo)" variant="secondary" size="sm" :loading="isAskingAgain" @click="askAgain(asked)">{{ t('states.retry') }}</UiButton>
              </template>
            </div>
            <div v-if="message === last && message.suggestions.length && sending === null && !isPaused" class="flex flex-wrap gap-2" data-testid="suggestions">
              <UiButton v-for="suggestion in message.suggestions" :key="suggestion" variant="soft" class="text-start" @click="send(suggestion)"><bdi>{{ suggestion }}</bdi></UiButton>
            </div>
          </template>
        </template>
        <ClaudeBubble v-if="sending !== null" :text="sending.text"><AssistantPhoto v-if="sending.photo" :load="() => sending!.photo!" /></ClaudeBubble>
        <div v-if="talk.isLost.value" class="flex flex-col items-start gap-2" data-testid="answer-lost">
          <UiNotice kind="attention">{{ t('assistant.failed.lost') }}</UiNotice>
          <UiButton variant="secondary" size="sm" @click="talk.refresh()">{{ t('assistant.look_again') }}</UiButton>
        </div>
        <ClaudeThinking v-else-if="isThinking" :text="t('assistant.thinking')" />

        <ClaudePaused v-if="isPaused" :unsent="unsent" :photo="unsentPhoto">
          <template v-if="unsentPhoto" #photo><AssistantPhoto :load="() => unsentPhoto!" /></template>
          <template v-if="can('transactions.create')" #action><UiButton variant="secondary" size="sm" :to="localePath('/app/transactions/new')">{{ t('assistant.limit.by_hand') }}</UiButton></template>
        </ClaudePaused>
        <section v-else-if="usedUpUntil !== null" class="flex flex-col gap-3 rounded-card bg-surface p-5" data-testid="limit">
          <h2 class="text-section">{{ t('assistant.limit.title') }}</h2>
          <p class="text-body text-muted">{{ limitText }}</p>
          <UiButton v-if="can('transactions.create')" class="self-start max-sm:w-full" :to="localePath('/app/transactions/new')">{{ t('assistant.limit.by_hand') }}</UiButton>
        </section>
      </div>

      <div v-if="usedUpUntil === null && !isPaused" class="sticky bottom-0 -mx-1 flex flex-col gap-2 bg-ground px-1 pt-2 pb-3">
        <UiNotice v-if="talk.failure.value" kind="danger" data-testid="send-error">
          {{ talk.failure.value }}
          <template v-if="talk.isFull.value" #action><UiButton variant="secondary" size="sm" @click="startNew">{{ t('assistant.new') }}</UiButton></template>
        </UiNotice>
        <ClaudeBox ref="box" v-model="text" v-model:photo="photo" photos :placeholder="placeholder" :label="t('assistant.placeholder')" :pending="isThinking" @send="sendBox" />
        <p class="text-center text-caption text-muted">{{ t('assistant.note') }}</p>
      </div>
      <div ref="end" />
    </div>

    <AssistantChats v-if="!support.active" v-model:open="chatsOpen" @choose="go" @deleted="onDeleted" />
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
