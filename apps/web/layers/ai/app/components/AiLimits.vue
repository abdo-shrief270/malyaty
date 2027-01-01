<script setup lang="ts">
import type { AdminAiSettings } from '../types/ai'
import type { ApiData } from '~/types/api'

// Claude for the whole app: on or off, and what it may cost in a month (PATCH /admin/ai/settings). What stops Claude at once
// is asked first.
const props = defineProps<{
  settings: AdminAiSettings
  /** What the limit counts for the running month until now, read first when it has to be; null when nobody can say. */
  askSpent: () => Promise<number | null>
}>()
const emit = defineEmits<{ changed: [settings: AdminAiSettings]; lost: [] }>()

const { t } = useI18n()
const api = useAdminApi()
const labels = useAdminLabels()
const toasts = useToasts()
const turn = useAdminAction()
const save = useAdminAction()

const lost = ref<'turn' | 'save' | null>(null)
const errorOf = (part: 'turn' | 'save'): string | null => (lost.value === part ? t('claude.admin.limits.lost') : (part === 'turn' ? turn : save).error.value)
async function send(part: 'turn' | 'save', body: Partial<Pick<AdminAiSettings, 'is_enabled' | 'monthly_limit_micros'>>, about: string): Promise<boolean> {
  lost.value = null
  const { ok, value } = await (part === 'turn' ? turn : save).run(async () => {
    try {
      return await api.patch<ApiData<AdminAiSettings>>('/ai/settings', body)
    } catch (cause) {
      if (isAnswerLost(cause)) lost.value = part
      throw cause
    }
  }, about)
  if (ok) emit('changed', value.data)
  // It may have been made all the same.
  else if (lost.value) emit('lost')
  return ok
}

// --- on or off --------------------------------------------------------------------------------------------------------
const offOpen = ref(false)
async function toggle(isEnabled: boolean): Promise<void> {
  turn.clear()
  lost.value = null
  if (!isEnabled) offOpen.value = true
  else if (await send('turn', { is_enabled: true }, t('claude.admin.limits.on_about'))) toasts.success(t('claude.admin.limits.on_done'))
}
async function switchOff(): Promise<void> {
  if (!(await send('turn', { is_enabled: false }, t('claude.admin.limits.off_title')))) return
  offOpen.value = false
  toasts.success(t('claude.admin.limits.off_done'))
}

// --- the limit --------------------------------------------------------------------------------------------------------
const textOf = (micros: number | null): string => (micros === null ? '' : plainMicros(micros))
const limit = ref(textOf(props.settings.monthly_limit_micros))
watch(
  () => props.settings.monthly_limit_micros,
  (now, before) => {
    if (limit.value === textOf(before)) limit.value = textOf(now)
  },
)
const checked = ref(false)
const wanted = computed(() => (limit.value.trim() ? parseDollars(limit.value) : null))
const isValid = computed(() => !limit.value.trim() || (wanted.value !== null && wanted.value >= AI_LIMIT.min && wanted.value <= AI_LIMIT.max))
const limitError = computed(() => (checked.value && !isValid.value ? t('claude.admin.limits.invalid') : save.fieldError('monthly_limit_micros')))

/** A limit that would stop Claude at once, as far as we know, and by what. */
const low = ref<{ limit: number; spent: number | null } | null>(null)
const lowOpen = ref(false)
const isAsking = ref(false)
async function askLimit(): Promise<void> {
  checked.value = true
  if (isAsking.value || save.pending.value) return
  save.clear()
  lost.value = null
  if (!isValid.value) return
  const next = wanted.value
  if (next !== null && props.settings.is_enabled && !props.settings.is_paused) {
    isAsking.value = true
    const spent = await props.askSpent()
    isAsking.value = false
    if (spent === null || next <= spent) {
      low.value = { limit: next, spent }
      lowOpen.value = true
      return
    }
  }
  await saveLimit(next)
}
async function saveLimit(next: number | null): Promise<void> {
  const amount = next === null ? '' : labels.dollars(next, { short: true })
  if (!(await send('save', { monthly_limit_micros: next }, next === null ? t('claude.admin.limits.none_about') : t('claude.admin.limits.about', { amount })))) return
  // Unless another one was typed meanwhile.
  if (isValid.value && wanted.value === next) {
    limit.value = textOf(next)
    checked.value = false
  }
  lowOpen.value = false
  toasts.success(next === null ? t('claude.admin.limits.none_done') : t('claude.admin.limits.done', { amount }))
}
</script>

<template>
  <UiCard :title="t('claude.admin.limits.title')" data-testid="ai-limits">
    <div class="flex items-center justify-between gap-4">
      <div>
        <p class="text-row text-ink" aria-hidden="true">{{ t('claude.admin.limits.switch') }}</p>
        <p class="text-caption text-muted">{{ t('claude.admin.limits.switch_text') }}</p>
      </div>
      <UiSwitch :model-value="settings.is_enabled" :label="t('claude.admin.limits.switch')" hide-label :loading="turn.pending.value" data-testid="ai-switch" @toggle="toggle" />
    </div>
    <UiNotice v-if="errorOf('turn') && !offOpen" kind="danger" class="mt-3 bg-ground!" data-testid="switch-error">{{ errorOf('turn') }}</UiNotice>

    <form class="mt-3 flex flex-col gap-2" novalidate data-testid="limit-form" @submit.prevent="askLimit">
      <div class="flex items-start gap-2.5">
        <UiInput v-model="limit" class="min-w-0 flex-1" :label="t('claude.admin.limits.limit')" name="limit" inputmode="decimal" dir="ltr" :maxlength="12" :hint="t('claude.admin.limits.limit_hint')" :error="limitError" />
        <UiButton type="submit" variant="secondary" class="mt-[29px]" :loading="isAsking || save.pending.value" data-testid="save-limit">{{ t('common.save') }}</UiButton>
      </div>
      <UiNotice v-if="errorOf('save') && !lowOpen && !limitError" kind="danger" class="bg-ground!" data-testid="limit-error">{{ errorOf('save') }}</UiNotice>
      <p class="text-caption text-muted">{{ t('claude.admin.limits.emails') }}</p>
    </form>

    <UiConfirmDialog
      v-model:open="offOpen"
      :title="t('claude.admin.limits.off_title')"
      :message="t('claude.admin.limits.off_text')"
      :confirm-label="t('claude.admin.limits.off_action')"
      danger
      :pending="turn.pending.value"
      :error="errorOf('turn')"
      @confirm="switchOff"
    />
    <UiConfirmDialog
      v-model:open="lowOpen"
      :title="t('claude.admin.limits.low_title')"
      :message="low?.spent == null ? t('claude.admin.limits.low_unknown') : t('claude.admin.limits.low_text', { spent: labels.dollars(low.spent) })"
      :confirm-label="t('claude.admin.limits.low_action')"
      danger
      :pending="save.pending.value"
      :error="errorOf('save')"
      @confirm="low && saveLimit(low.limit)"
    />
  </UiCard>
</template>
