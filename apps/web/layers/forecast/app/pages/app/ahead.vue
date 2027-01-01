<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Forecast } from '../../types/forecast'

// Ahead: the lowest the balance gets, the balance day by day, what would change it ("What if?", of the layer planning), and
// how "You can spend" is worked out. How far it looks and the change that is tried are in the address.
const { t, locale } = useI18n()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const accounts = useAccounts()
const { lowestText, missingText, day } = useForecastText()
useHead({ title: () => t('forecast.title') })

/** The numbers stand on the balances. */
const canView = computed(() => can('forecast.view') && can('accounts.view'))
const { filters } = useQueryFilters(['months', 'scenario'])
const spans = ['3', '6', '12'] as const
const months = computed(() => Number(oneOf(filters.months, spans) ?? '3'))

const forecast = useRecord<Forecast | null>(async () => (canView.value ? (await api.get<ApiData<Forecast>>('/forecast', { query: { months: months.value } })).data : null))
const scenarios = useScenarios(
  () => filters.scenario,
  () => months.value,
)
watch(months, () => void forecast.load())
// Somebody else's money does not move while this is open; what this member records does.
watch(
  () => accounts.list.value?.map((account) => `${account.id} ${account.current_balance.amount}`).join() ?? null,
  (now, before) => now !== null && before !== null && void reload(),
)
async function reload(): Promise<void> {
  await Promise.all([forecast.refresh(), scenarios.refresh()])
}

const shown = computed(() => forecast.data.value)
const isShort = computed(() => (shown.value?.lowest.balance.amount ?? 0) < 0)
const tried = computed(() => scenarios.view.value)
const points = computed(() => (tried.value?.points ?? shown.value?.points ?? []).map(({ on, balance }) => ({ on, balance: balance.amount })))
const second = computed(() => tried.value?.points.map((point) => point.with_changes.amount) ?? null)
const names = computed<[string, string] | undefined>(() => (tried.value && scenarios.chosen.value ? [t('forecast.chart.as_is'), t('forecast.chart.with', { name: isolate(scenarios.chosen.value.name) })] : undefined))

/** "16,300 on 26 Mar"; the grid beside it says in which currency. */
const figure = (amount: { amount: number; currency: string }): string => {
  const { sign, number } = moneyParts(amount.amount, amount.currency, locale.value)
  return `${sign}${number}`
}
const marks = computed(() => {
  const plain = tried.value?.lowest ?? shown.value?.lowest
  const changed = tried.value?.lowest_with_changes
  const index = (on: string): number => points.value.findIndex((point) => point.on === on)
  const words = (lowest: { on: string; balance: { amount: number; currency: string } }): string => t('forecast.chart.mark', { amount: figure(lowest.balance), day: day(lowest.on) })
  return [
    ...(plain ? [{ index: index(plain.on), of: 'first' as const, text: words(plain) }] : []),
    // The same day is named once, and where nothing changes there is one dot.
    ...(changed && plain && (changed.balance.amount !== plain.balance.amount || changed.on !== plain.on) ? [{ index: index(changed.on), of: 'second' as const, text: changed.on === plain.on ? figure(changed.balance) : words(changed) }] : []),
  ].filter((mark) => mark.index >= 0)
})

const isTable = ref(false)
const title = useId()

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(): Promise<void> {
  await forecast.load()
  await giveFocusBack()
}
// "How is it worked out?" leads here, and what is above it comes later than the page.
watch(
  () => !forecast.pending.value,
  async (isThere, wasThere) => {
    if (!isThere || wasThere || route.hash !== '#worked-out') return
    await nextTick()
    const part = document.querySelector<HTMLElement>('#worked-out')
    part?.scrollIntoView?.()
    if (isFocusLost()) part?.focus({ preventScroll: true })
  },
)
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <template v-if="!canView">
      <UiPageHeader :title="t('forecast.title')" />
      <SettingsNoAccess />
    </template>
    <div v-else class="flex flex-col gap-[22px]">
      <UiPageHeader :title="t('forecast.title')" class="mb-0!">
        <template #actions>
          <div class="flex flex-wrap gap-2" role="group" :aria-label="t('forecast.spans.label')" data-testid="spans">
            <CategoryFilterChip v-for="span in spans" :key="span" :label="t(`forecast.spans.${span}`)" :pressed="String(months) === span" :data-span="span" @click="filters.months = span === '3' ? '' : span" />
          </div>
        </template>
      </UiPageHeader>

      <UiSkeleton v-if="forecast.pending.value && !shown" shape="card" />
      <UiErrorState v-else-if="forecast.error.value || !shown" :error="forecast.error.value" @retry="retry" />
      <div v-else class="flex flex-col gap-[22px] transition-opacity" :class="{ 'opacity-60': forecast.pending.value }" :aria-busy="forecast.pending.value || undefined" data-testid="forecast">
        <UiNotice v-if="forecast.stale.value" kind="attention" data-testid="stale">
          {{ t('contacts.stale') }}
          <template #action><UiButton variant="secondary" size="sm" @click="reload()">{{ t('states.retry') }}</UiButton></template>
        </UiNotice>

        <section data-testid="lowest">
          <p class="text-section font-medium! text-muted">{{ t(isShort ? 'forecast.lowest.short' : 'forecast.lowest.title') }}</p>
          <UiMoney :amount="Math.abs(shown.lowest.balance.amount)" :currency="shown.lowest.balance.currency" class="max-w-full flex-wrap text-hero text-ink [&>:not(.ltr-run)]:text-[1.5rem] [&>.ltr-run]:break-all" />
          <p class="text-body text-muted">{{ lowestText(shown.lowest) }}</p>
          <p v-if="shown.missing_currencies.length" class="text-caption text-attention" data-testid="forecast-missing">{{ missingText(shown.missing_currencies) }}</p>
        </section>

        <section class="rounded-card bg-surface p-5 lg:p-[22px]" :aria-labelledby="title" data-testid="day-by-day">
          <ForecastChart :points="points" :currency="shown.in_accounts.currency" :label="t('forecast.chart.label')" :second="second" :names="names" :marks="marks">
            <template #head="{ unit }">
              <header class="flex flex-wrap items-baseline justify-between gap-x-4">
                <h2 :id="title" class="text-section text-ink">{{ t('forecast.chart.title') }}</h2>
                <p class="text-caption text-muted">{{ unit }}</p>
              </header>
            </template>
          </ForecastChart>
          <UiNotice v-if="scenarios.failed.value" kind="attention" class="mt-3" data-testid="scenario-failed">
            {{ t('forecast.chart.no_second') }}
            <template #action><UiButton variant="secondary" size="sm" @click="scenarios.retry()">{{ t('states.retry') }}</UiButton></template>
          </UiNotice>
          <UiButton variant="secondary" size="sm" class="mt-3" :aria-expanded="isTable" data-testid="as-table" @click="isTable = !isTable">{{ t(isTable ? 'forecast.table.hide' : 'forecast.table.show') }}</UiButton>
          <ForecastTable v-if="isTable" class="mt-3" :forecast="shown" :view="tried" :names="names" />
        </section>
      </div>

      <div class="grid items-start gap-[22px] lg:grid-cols-2">
        <ScenarioCard v-if="scenarios.canView.value" :scenarios="scenarios" :currency="shown?.in_accounts.currency ?? null" :months="months" @choose="filters.scenario = $event" />
        <ForecastWorkedOut @changed="reload()" />
      </div>
    </div>
  </div>
</template>
