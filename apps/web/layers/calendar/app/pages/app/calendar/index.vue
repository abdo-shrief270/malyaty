<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { CalendarAnswer, CalendarDay } from '../../../types/calendar'

// The days money comes and goes, a month at a time. The month is in the address. A day opens as a dialog on a wide screen; on
// a phone its list takes the place of the one under the month.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { today } = useExchangeRates()
const { missingText } = useForecastText()
useHead({ title: () => t('calendar.title') })

const canView = computed(() => can('calendar.view'))
const now = computed(() => budgetMonthOf(today.value))
const { filters } = useQueryFilters(['month'])
const month = computed(() => (isBudgetMonth(filters.month) && filters.month <= addBudgetMonths(now.value, CALENDAR_MONTHS_AHEAD) ? filters.month : now.value))

const page = useRecord<CalendarAnswer | null>(async () => (canView.value ? (await api.get<ApiData<CalendarAnswer>>('/calendar', { query: budgetMonthDays(month.value) })).data : null))
const selected = ref<string | null>(null)
const isOpen = ref(false)
watch(month, () => {
  selected.value = null
  isOpen.value = false
  void page.load()
  // At the last month the arrow goes away.
  void keepFocusOn('[data-testid="month-before"]', '[data-testid="month-after"]')
})
const shown = computed(() => page.data.value)
const days = computed(() => shown.value?.days ?? [])
const day = computed<CalendarDay | null>(() => days.value.find((one) => one.on === selected.value) ?? null)

/** What is still to come, in the month of today; in the others all of it. */
const isNow = computed(() => month.value === now.value)
const showsAll = ref(false)
watch(month, () => (showsAll.value = false))
const listed = computed(() => (day.value ? [day.value] : isNow.value && !showsAll.value ? days.value.filter((one) => one.on >= (shown.value?.today ?? today.value)) : days.value))
const listTitle = computed(() => (day.value ? forecastWeekday(day.value.on, locale.value) : isNow.value && !showsAll.value ? t('calendar.next') : t('calendar.days_of', { month: budgetMonthName(month.value, locale.value) })))
const canAdd = computed(() => can('scheduled.create') && can('transactions.create'))

function open(on: string): void {
  const isWide = window.matchMedia?.('(min-width: 768px)').matches
  selected.value = !isWide && selected.value === on ? null : on
  isOpen.value = !!isWide
}
watch(isOpen, (is) => {
  if (!is) selected.value = null
})
function showWhole(): void {
  selected.value = null
  showsAll.value = true
  void keepFocus('[data-testid="day-list"]')
}

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(): Promise<void> {
  await page.load()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <template v-if="!canView">
      <UiPageHeader :title="t('calendar.title')" />
      <SettingsNoAccess />
    </template>
    <div v-else class="flex flex-col gap-[22px]">
      <UiPageHeader :title="t('calendar.title')" class="mb-0!">
        <template #actions>
          <CalendarMonthNav :month="month" :now="now" />
          <UiButton v-if="can('calendar.create')" variant="secondary" icon="calendar-plus" :to="localePath('/app/calendar/phone')" data-testid="to-phone">{{ t('calendar.to_phone') }}</UiButton>
        </template>
      </UiPageHeader>

      <UiSkeleton v-if="page.pending.value" shape="card" />
      <UiErrorState v-else-if="page.error.value || !shown" :error="page.error.value" @retry="retry" />
      <template v-else>
        <div v-if="month >= now && days.length" class="grid grid-cols-2 gap-[14px] sm:gap-[18px]" data-testid="still">
          <UiStatTile :label="t('calendar.still_in')"><UiMoney v-bind="shown.still_in" plus class="max-w-full flex-wrap" /></UiStatTile>
          <UiStatTile :label="t('calendar.still_out')"><UiMoney v-bind="shown.still_out" class="max-w-full flex-wrap" /></UiStatTile>
        </div>
        <p v-if="shown.missing_currencies.length" class="text-caption text-attention" data-testid="calendar-missing">{{ missingText(shown.missing_currencies) }}</p>

        <CalendarMonthGrid :month="month" :today="shown.today" :days="days" :selected="selected" @open="open" />

        <UiCard v-if="!days.length" data-testid="calendar-empty">
          <UiEmptyState :message="t(canAdd ? 'calendar.empty' : 'calendar.empty_viewer', { month: budgetMonthName(month, locale) })" :action-label="canAdd ? t('calendar.add') : undefined" :action-to="canAdd ? localePath('/app/scheduled/new') : undefined" />
        </UiCard>
        <UiCard v-else class="outline-none md:hidden" :title="listTitle" tabindex="-1" data-testid="day-list">
          <template v-if="day || (isNow && !showsAll && listed.length < days.length)" #action>
            <button type="button" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="whole-month" @click="showWhole">{{ t('calendar.whole_month') }}</button>
          </template>
          <CalendarDayList v-if="listed.length" :days="listed" :today="shown.today" :one="!!day" />
          <p v-else class="py-2 text-body text-muted">{{ t('calendar.rest_done') }}</p>
        </UiCard>
      </template>
    </div>

    <UiDialog v-model:open="isOpen" :title="day ? forecastWeekday(day.on, locale) : ''">
      <CalendarDayList v-if="day && shown" :days="[day]" :today="shown.today" one data-testid="day-dialog" />
      <template #actions><UiButton variant="secondary" size="sm" data-testid="day-close" @click="isOpen = false">{{ t('calendar.close') }}</UiButton></template>
    </UiDialog>
  </div>
</template>
