<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { ForecastSettings } from '../types/forecast'

// What counts in "You can spend", for everybody in the workspace.
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ settings: ForecastSettings; withCards: boolean; withGoals: boolean }>()
const emit = defineEmits<{ saved: [now: ForecastSettings]; behind: [] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const form = useFormSubmit()
const stillHere = useStillHere()
const id = useId()

type Wanted = Pick<ForecastSettings, 'card_payment' | 'with_goals'>
const now = (): Wanted => ({ card_payment: props.settings.card_payment, with_goals: props.settings.with_goals })
const draft = reactive<Wanted>(now())
watch(open, (isOpen) => {
  if (!isOpen) return
  Object.assign(draft, now())
  form.clear()
})
const isDirty = computed(() => open.value && (draft.card_payment !== props.settings.card_payment || draft.with_goals !== props.settings.with_goals))
const guard = useUnsavedGuard(() => isDirty.value)
const cards = computed(() => (['full', 'minimum'] as const).map((value) => ({ value, label: t(`forecast.settings.card.${value}`) })))

async function save(): Promise<void> {
  if (form.pending.value) return
  const wanted = { ...draft }
  const { ok, value } = await form.run(async () => {
    try {
      return (await api.put<ApiData<ForecastSettings>>('/forecast/settings', wanted)).data
    } catch (cause) {
      // Saving the same once more changes nothing.
      if (isBehind(cause) && stillHere()) emit('behind')
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  open.value = false
  emit('saved', value)
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="t('forecast.settings.title')" :description="t('forecast.settings.text')" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" class="flex flex-col gap-4" data-testid="forecast-settings" @submit.prevent="save">
      <UiSelect v-if="withCards" v-model="draft.card_payment" name="card_payment" :label="t('forecast.settings.card.label')" :options="cards" :error="form.fieldError('card_payment')" />
      <div v-if="withGoals">
        <UiSwitch v-model="draft.with_goals" :label="t('forecast.settings.goals')" data-testid="settings-goals" />
        <p class="text-caption text-muted">{{ t('forecast.settings.goals_hint') }}</p>
      </div>
      <UiNotice v-if="form.error.value" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="settings-save">{{ t('common.save') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
