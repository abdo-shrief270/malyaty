<script setup lang="ts">
// What the user agrees to before anything of theirs goes to Claude. Change the words together with `consent_version` of the
// API (apps/api/app/Modules/Ai/config/ai.php), CLAUDE_TEXT_VERSION and the privacy policy: everybody is asked again then.
defineProps<{ agreeLabel: string; refuseLabel: string }>()
const emit = defineEmits<{ agreed: []; refused: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const claude = useClaude()
const form = useFormSubmit()
const headingId = useId()
// The user agrees, and nobody for them: the API refuses it to support as well.
const { state: support } = useImpersonation()

const points = [
  { key: 'sent', icon: 'message-circle' },
  { key: 'asks', icon: 'shield-check' },
  { key: 'undo', icon: 'undo-2' },
]

async function agree(): Promise<void> {
  const { ok } = await form.run(claude.agree)
  // Only a parent that keeps this on the screen hears it; others watch `hasAgreed`.
  if (ok) emit('agreed')
}
</script>

<template>
  <ClaudeSupport v-if="support.active">
    <template #action><UiButton variant="secondary" size="sm" data-testid="refuse" @click="emit('refused')">{{ refuseLabel }}</UiButton></template>
  </ClaudeSupport>
  <section v-else class="flex flex-col gap-3.5 rounded-card bg-surface p-5" :aria-labelledby="headingId" data-testid="claude-consent">
    <h2 :id="headingId" class="text-section">{{ t('claude.consent.title') }}</h2>
    <p v-if="claude.agreedBefore.value" class="text-body" data-testid="consent-again">{{ t('claude.consent.again') }}</p>
    <p v-for="point in points" :key="point.key" class="flex items-start gap-3 text-body">
      <UiIcon :name="point.icon" :size="20" class="mt-0.5 shrink-0 text-primary-strong" />
      <span class="min-w-0 flex-1">{{ t(`claude.consent.${point.key}`) }}</span>
    </p>
    <NuxtLink :to="localePath('/privacy')" target="_blank" class="self-start text-caption font-semibold text-primary underline-offset-4 hover:underline">{{ t('claude.consent.more') }}</NuxtLink>
    <UiNotice v-if="!claude.isTextKnown.value" kind="attention" data-testid="consent-old-page">{{ t('claude.consent.old_page') }}</UiNotice>
    <UiNotice v-else-if="form.error.value" kind="danger" data-testid="consent-error">{{ form.error.value }}</UiNotice>
    <div class="flex flex-col gap-2 sm:flex-row">
      <UiButton v-if="!claude.isTextKnown.value" class="max-sm:w-full" data-testid="consent-reload" @click="hardReload">{{ t('claude.consent.reload') }}</UiButton>
      <UiButton v-else :loading="form.pending.value" class="max-sm:w-full" data-testid="agree" @click="agree">{{ agreeLabel }}</UiButton>
      <UiButton variant="secondary" :disabled="form.pending.value" class="max-sm:w-full" data-testid="refuse" @click="emit('refused')">{{ refuseLabel }}</UiButton>
    </div>
  </section>
</template>
