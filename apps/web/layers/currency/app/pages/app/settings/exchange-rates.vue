<script setup lang="ts">
import type { ExchangeRate } from '../../../types/currency'

// The exchange rates of a day against the workspace's base currency (packages/contracts/openapi/currency.yaml). Seeing them
// needs `multi_currency.view`; the workspace's own rate for the day `multi_currency.manage`. The capabilities keep
// both while the module is off, so that is the API's answer (`403 module_disabled`).
const { t, te, locale } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const rates = useExchangeRates()
const currencies = useCurrencies()
const toasts = useToasts()

useHead({ title: () => t('currency.section') })

// --- the day --------------------------------------------------------------------------------------------------------
/** Null is today, whichever day that is by now. */
const day = ref<string | null>(null)
const shown = computed(() => rates.ratesOf(day.value))
const error = computed(() => rates.errorOf(day.value))
const isOff = computed(() => isApiError(error.value) && error.value.is('module_disabled'))

const dayText = ref('')
const dayChecked = ref(false)
const dayWrong = computed(() => !dayText.value || dayText.value < FIRST_RATE_DAY || dayText.value > rates.today.value)
const dayError = computed(() => (dayChecked.value && dayWrong.value ? t('currency.day.out_of_range', { first: formatDate(FIRST_RATE_DAY, locale.value) }) : null))
// Today is the API's to say, so the field follows when the answer is there.
watch([day, rates.today], () => (dayText.value = day.value ?? rates.today.value), { immediate: true })

// A date that is half typed ("0002-12-20") is not asked for.
function pickDay(event: Event): void {
  dayText.value = (event.target as HTMLInputElement).value
  if (dayWrong.value) return
  dayChecked.value = false
  day.value = dayText.value === rates.today.value ? null : dayText.value
}

function goToToday(): void {
  dayChecked.value = false
  day.value = null
  dayText.value = rates.today.value
}

watch(day, () => void rates.load(day.value))
onMounted(() => {
  watch(locale, () => void currencies.load(), { immediate: true })
  // Another screen may have loaded today a while ago: show it, and ask for the newest behind it.
  void rates.refresh(null)
})

// --- the list -------------------------------------------------------------------------------------------------------
interface Row {
  code: string
  name: string
  rate: ExchangeRate | null
}

const query = ref('')
const all = ref(false)

const rows = computed<Row[]>(() => {
  if (!shown.value) return []
  const { rates: known, base } = shown.value
  const rateOf = new Map(known.map((rate) => [rate.base, rate]))
  // Without the list of currencies the rates still have their codes, and the browser their names.
  const list = currencies.list.value ?? known.map(({ base: code }) => ({ code, name: currencies.nameOf(code), symbol: code, minor_unit: currencies.exponentOf(code) }))
  return searchCurrencies(orderCurrencies(list.filter((currency) => currency.code !== base)), query.value).map(({ code, name }) => ({ code, name, rate: rateOf.get(code) ?? null }))
})
// Of 150 currencies the ones of the region and the workspace's own rates are shown at first. One without a rate is
// shown to somebody who looks for it.
const listed = computed(() => (query.value.trim() ? rows.value : rows.value.filter((row) => row.rate)))
const visible = computed(() => (all.value || query.value.trim() ? listed.value : listed.value.filter((row) => isUsualCurrency(row.code) || row.rate?.source === 'override')))
const hiddenCount = computed(() => listed.value.length - visible.value.length)

const provider = computed(() => shown.value?.rates.find((rate) => rate.provider)?.provider ?? null)
const providerName = computed(() => (provider.value && te(`currency.providers.${provider.value}`) ? t(`currency.providers.${provider.value}`) : provider.value))

// --- the workspace's own rate -----------------------------------------------------------------------------------------
const formOpen = ref(false)
const editing = ref<string | null>(null)

function edit(code: string | null): void {
  editing.value = code
  formOpen.value = true
}

// What was saved is on screen.
function onSaved(code: string): void {
  if (!visible.value.some((row) => row.code === code)) query.value = ''
}

const target = ref<Row | null>(null)
const askOpen = ref(false)
const ask = useFormSubmit()
// The button that opened the question goes away with the rate, also when that was removed without an answer.
let giveBack: ReturnType<typeof rowPlace>
watch(askOpen, (isOpen) => {
  if (!isOpen) void giveBack()
})

function question(row: Row): void {
  target.value = row
  giveBack = rowPlace('data-currency', row.code, '[data-testid="add-rate"], [data-testid="day"]')
  ask.clear()
  askOpen.value = true
}

async function remove(): Promise<void> {
  const row = target.value
  if (!row || !shown.value) return
  const { on, base } = shown.value
  const { ok } = await ask.run(() => rates.removeOwn(on, row.code, base))
  if (!ok) return
  askOpen.value = false
  toasts.success(t('currency.own.removed', { name: row.name }))
}
</script>

<template>
  <SettingsNoAccess v-if="!rates.canView.value" />
  <UiCard v-else-if="isOff" :title="t('currency.section')">
    <div class="flex flex-col items-start gap-3" data-testid="module-off">
      <p class="text-body text-ink">{{ t('currency.off.text') }}</p>
      <UiButton v-if="can('entitlements.manage')" size="sm" :to="`${localePath('/app/settings/features')}#module-multi_currency`" data-testid="to-features">{{ t('currency.off.action') }}</UiButton>
      <p v-else class="text-body text-muted">{{ t('currency.off.ask') }}</p>
    </div>
  </UiCard>
  <UiCard v-else :title="t('currency.section')" :description="t('currency.text')">
    <template v-if="rates.canManage.value && shown?.rates.length" #action>
      <UiButton size="sm" icon="plus" data-testid="add-rate" @click="edit(null)">{{ t('currency.own.set') }}</UiButton>
    </template>

    <div class="mb-3 flex flex-wrap items-start gap-3">
      <UiField v-slot="{ id, describedBy, invalid }" :label="t('currency.day.label')" :error="dayError" class="w-full sm:w-52">
        <input
          :id="id"
          type="date"
          name="on"
          :value="dayText"
          :min="FIRST_RATE_DAY"
          :max="rates.today.value"
          :aria-describedby="describedBy"
          :aria-invalid="invalid || undefined"
          class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
          :class="invalid ? 'border-danger' : 'border-muted/70'"
          data-testid="day"
          @input="pickDay"
          @blur="dayChecked = true"
        >
      </UiField>
      <UiInput v-model="query" type="search" name="search" class="min-w-0 flex-1 basis-56" :label="t('currency.search.label')" :placeholder="t('currency.search.placeholder')" :maxlength="60" />
    </div>

    <UiAsync :pending="!shown && !error" :error="error" :skeleton-count="8" @retry="rates.refresh(day)">
      <div class="flex flex-wrap items-center gap-x-4">
        <h3 class="text-body font-semibold text-ink" role="status" data-testid="day-shown">{{ day ? t('currency.day.on', { date: formatDate(shown?.on, locale) }) : t('currency.day.today', { date: formatDate(shown?.on, locale) }) }}</h3>
        <UiButton v-if="day" variant="link" data-testid="to-today" @click="goToToday">{{ t('currency.day.back') }}</UiButton>
      </div>
      <UiEmptyState v-if="!shown?.rates.length && !query.trim()" :message="t('currency.empty')" :action-label="rates.canManage.value ? t('currency.own.set') : undefined" @action="edit(null)" />
      <p v-else-if="!visible.length && query.trim()" role="status" class="py-3 text-body text-muted" data-testid="no-match">{{ t('currency.search.none', { query: query.trim() }) }}</p>
      <template v-else>
        <ul class="divide-y divide-line" data-testid="rates">
          <ExchangeRateRow
            v-for="row in visible"
            :key="row.code"
            :code="row.code"
            :name="row.name"
            :rate="row.rate"
            :on="shown!.on"
            :can-manage="rates.canManage.value"
            @edit="edit(row.code)"
            @remove="question(row)"
          />
        </ul>
        <UiButton v-if="hiddenCount" variant="secondary" size="sm" class="mt-2" data-testid="show-all" @click="all = true">{{ t('currency.show_all', { count: hiddenCount }) }}</UiButton>
        <p v-if="providerName" class="mt-4 text-caption text-muted">{{ t('currency.provider', { provider: providerName }) }}</p>
      </template>
    </UiAsync>

    <ExchangeRateFormDialog v-if="shown" v-model:open="formOpen" :day="shown" :currency="editing" @saved="onSaved" />
    <UiConfirmDialog
      v-model:open="askOpen"
      :title="t('currency.own.remove_title', { name: target?.name ?? '' })"
      :message="t('currency.own.remove_text', { date: formatDate(shown?.on, locale) })"
      :confirm-label="t('currency.own.remove')"
      danger
      :pending="ask.pending.value"
      :error="ask.error.value"
      @confirm="remove"
    />
  </UiCard>
</template>
