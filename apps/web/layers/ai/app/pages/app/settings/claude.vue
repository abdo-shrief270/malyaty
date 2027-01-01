<script setup lang="ts">
// Settings, Claude: the agreement, and taking it back. Who agreed to an older text can do that too: their chats are still there.
const { t, locale } = useI18n()
const claude = useClaude()
const toasts = useToasts()
const form = useFormSubmit()
const { state: support } = useImpersonation()
const loading = ref(!claude.isLoaded.value)
const asking = ref(false)

useHead({ title: () => t('claude.settings.title') })

async function load(): Promise<void> {
  loading.value = true
  await claude.load()
  loading.value = false
}
onMounted(load)

const agreedOn = computed(() => formatDate(claude.consent.value?.agreed_at?.slice(0, 10) ?? null, locale.value))

async function stop(): Promise<void> {
  const { ok } = await form.run(claude.withdraw)
  if (!ok) return
  asking.value = false
  toasts.success(t('claude.settings.stopped'))
}
</script>

<template>
  <div class="max-w-2xl">
    <h2 class="mb-1 text-section">{{ t('claude.settings.title') }}</h2>
    <p class="mb-5 text-body text-muted">{{ t('claude.settings.text') }}</p>
    <ClaudePaused v-if="!loading && claude.isPaused.value" class="mb-5" />
    <UiSkeleton v-if="loading" shape="card" />
    <UiErrorState v-else-if="!claude.isLoaded.value" @retry="load" />
    <p v-else-if="!claude.isAvailable.value" class="text-body" data-testid="claude-unavailable">{{ t('claude.settings.unavailable') }}</p>
    <UiCard v-else-if="claude.hasAgreed.value" class="flex flex-col items-start gap-4" data-testid="claude-agreed">
      <p class="flex items-start gap-3 text-body"><UiIcon name="circle-check" :size="20" class="mt-0.5 shrink-0 text-positive" />{{ t('claude.settings.agreed', { date: agreedOn }) }}</p>
      <UiButton v-if="!support.active" variant="secondary" icon="trash" data-testid="claude-stop" @click="asking = true">{{ t('claude.settings.stop') }}</UiButton>
    </UiCard>
    <ClaudeSupport v-else-if="support.active" />
    <template v-else>
      <p v-if="!claude.agreedBefore.value" class="mb-3 text-body">{{ t('claude.settings.not_agreed') }}</p>
      <ClaudeConsent :agree-label="t('claude.settings.agree')" :refuse-label="t('claude.settings.back')" @refused="$router.back()" />
      <UiButton v-if="claude.agreedBefore.value" variant="secondary" icon="trash" class="mt-5" data-testid="claude-stop" @click="asking = true">{{ t('claude.settings.stop') }}</UiButton>
    </template>
    <UiConfirmDialog
      v-model:open="asking"
      :title="t('claude.settings.stop_title')"
      :message="t('claude.settings.stop_text')"
      :confirm-label="t('claude.settings.stop')"
      danger
      :pending="form.pending.value"
      :error="form.error.value"
      @confirm="stop"
    />
  </div>
</template>
