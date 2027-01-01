<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { ForecastSettings } from '../types/forecast'

// How the number at the top of the home page is worked out, line by line, and what somebody can change about it.
const emit = defineEmits<{ changed: [] }>()

const { t, te } = useI18n()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const safe = useSafeToSpend()
const { day, missingText } = useForecastText()

const settings = useRecord(async () => (await api.get<ApiData<ForecastSettings>>('/forecast/settings')).data)
const withCards = computed(() => can('credit_cards.view'))
const withGoals = computed(() => can('goals.view'))
const canChange = computed(() => !!settings.data.value?.can.update && (withCards.value || withGoals.value))
const isChanging = ref(false)

/** What counts, in a sentence, for what this workspace has. */
const notes = computed(() => {
  const now = settings.data.value
  return [
    t(safe.data.value?.until.reason === 'month_end' ? 'forecast.worked_out.month_end' : 'forecast.worked_out.not_before'),
    now && withCards.value ? t(`forecast.worked_out.card.${now.card_payment}`) : null,
    now && withGoals.value ? t(`forecast.worked_out.goals.${now.with_goals ? 'yes' : 'no'}`) : null,
  ].filter((note) => note !== null)
})
const groupName = (group: string): string => t(te(`forecast.groups.${group}`) ? `forecast.groups.${group}` : 'forecast.groups.other')
const isShort = computed(() => (safe.data.value?.amount.amount ?? 0) < 0)

function saved(now: ForecastSettings): void {
  settings.set(now)
  void safe.refresh()
  emit('changed')
}
async function retry(): Promise<void> {
  await safe.retry()
  await keepFocus('#worked-out')
}
</script>

<template>
  <UiCard id="worked-out" tabindex="-1" class="scroll-mt-6 outline-none" :title="t('forecast.worked_out.title')" data-testid="worked-out">
    <UiAsync :pending="safe.pending.value" :error="safe.error.value" :skeleton-count="4" @retry="retry">
      <dl v-if="safe.data.value" class="divide-y divide-line">
        <div class="flex flex-wrap items-baseline justify-between gap-x-4 py-2.5">
          <dt class="text-body text-muted">{{ t('forecast.worked_out.now') }}</dt>
          <dd><UiMoney v-bind="safe.data.value.in_accounts" class="text-amount text-ink" /></dd>
        </div>
        <div v-for="group in safe.data.value.groups" :key="group.group" class="flex flex-wrap items-baseline justify-between gap-x-4 py-2.5" :data-group="group.group">
          <dt class="text-body text-muted">{{ groupName(group.group) }}</dt>
          <dd><UiMoney :amount="-group.amount.amount" :currency="group.amount.currency" class="text-amount text-ink" /></dd>
        </div>
        <div class="flex flex-wrap items-baseline justify-between gap-x-4 py-2.5" data-testid="worked-out-sum">
          <dt class="text-row text-ink">{{ t(isShort ? 'forecast.worked_out.short' : 'forecast.worked_out.sum', { day: day(safe.data.value.until.on) }) }}</dt>
          <dd><UiMoney :amount="Math.abs(safe.data.value.amount.amount)" :currency="safe.data.value.amount.currency" class="text-amount text-ink" /></dd>
        </div>
      </dl>
      <ForecastWaitingIncome v-if="safe.data.value" :movements="safe.data.value.waiting_income" class="mt-2" />
      <p v-if="safe.data.value?.missing_currencies.length" class="mt-2 text-caption text-attention" data-testid="worked-out-missing">{{ missingText(safe.data.value.missing_currencies) }}</p>
      <p class="mt-2 text-caption text-muted" data-testid="worked-out-notes">{{ notes.join(' ') }}</p>
      <UiButton v-if="canChange" variant="secondary" size="sm" icon="sliders" class="mt-3" data-testid="change-settings" @click="isChanging = true">{{ t('forecast.settings.open') }}</UiButton>
    </UiAsync>
    <ForecastSettingsDialog v-if="settings.data.value" v-model:open="isChanging" :settings="settings.data.value" :with-cards="withCards" :with-goals="withGoals" @saved="saved" @behind="settings.refresh()" />
  </UiCard>
</template>
