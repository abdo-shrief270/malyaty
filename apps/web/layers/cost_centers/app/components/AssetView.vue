<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import type { ApiData, ApiPage } from '~/types/api'
import type { AssetLog, AssetReminder, CostCenter, CostCenterSummary } from '../types/cost-centers'

// A car, or anything else with running costs: what it cost this year and for what, what to remember, and its fuel. All of it comes
// with the summary. Who may not see transactions gets the rest without the money.
//
//   alone   the only one there is: it stands in the place of the list, so nothing leads back to that
const props = withDefaults(defineProps<{ id: string; alone?: boolean }>(), { alone: false })

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can, field } = useCapabilities()
const stillHere = useStillHere()
const toasts = useToasts()
const { money, km, litres } = useAssetText()

interface Shown {
  costCenter: CostCenter
  reminders: AssetReminder[]
  logs: AssetLog[]
  costs: CostCenterSummary | null
}
const canView = computed(() => can('cost_centers.view'))
const path = `/cost-centers/${props.id}`
const page = useRecord<Shown | null>(async () => {
  if (!canView.value) return null
  if (can('transactions.view')) {
    const costs = (await api.get<ApiData<CostCenterSummary>>(`${path}/summary`)).data
    return { costCenter: costs.cost_center, reminders: costs.reminders, logs: costs.fuel_logs, costs }
  }
  const [one, reminders, logs] = await Promise.all([
    api.get<ApiData<CostCenter>>(path),
    api.get<ApiData<AssetReminder[]>>(`${path}/reminders`),
    api.get<ApiPage<AssetLog>>(`${path}/logs`, { query: { limit: 25 } }),
  ])
  return { costCenter: one.data, reminders: reminders.data.filter((reminder) => reminder.state !== 'done'), logs: logs.data.filter((log) => log.fuel_liters).slice(0, 5), costs: null }
})
const shown = computed(() => page.data.value)
const one = computed(() => shown.value?.costCenter ?? null)
const costs = computed(() => shown.value?.costs ?? null)
useHead({ title: () => one.value?.name ?? t('cost_centers.title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(): Promise<void> {
  await page.load()
  await giveFocusBack()
}

const showsFuel = computed(() => !!shown.value && hasFuelParts(shown.value.costCenter, shown.value.logs))
const mayAdd = computed(() => can('cost_centers.create') && !one.value?.is_archived)
const mayLog = computed(() => mayAdd.value && showsFuel.value)
const maySpend = computed(() => !one.value?.is_archived && can('transactions.view') && can('transactions.create') && field('transaction.cost_center'))

// --- what it cost ---------------------------------------------------------------------------------------------------------
const aboutCost = computed(() => {
  const now = costs.value
  if (!now) return ''
  if (!now.cost.amount) return t('cost_centers.cost.none')
  const kind = showsFuel.value ? 'car' : 'other'
  // In January the average of a month would be the year itself.
  return now.months === 1 ? t(`cost_centers.cost.this_month.${kind}`) : t(`cost_centers.cost.each_month.${kind}`, { amount: money(wholeUnits(now.average_per_month)) })
})
const largest = computed(() => costs.value?.categories[0]?.amount.amount ?? 0)
const spentLink = computed(() => localePath({ path: '/app/transactions', query: { type: 'expense', status: 'posted', cost_center: props.id, ...costs.value?.period } } as RouteLocationRaw))

// --- fuel or odometer -------------------------------------------------------------------------------------------------------
const logOpen = ref(false)
const { filters } = useQueryFilters(['log'] as const)
watch(
  () => filters.log === '1' && !!shown.value,
  (isAsked) => {
    if (!isAsked) return
    filters.log = ''
    // Whoever asks for it has something to write down, also for what is no car.
    if (mayAdd.value) logOpen.value = true
  },
  { immediate: true },
)
watch(logOpen, (isOpen) => {
  if (!isOpen) void keepFocusOn('[data-testid="add-log"]', '[data-testid="add-cost"]')
})

// --- the archive ------------------------------------------------------------------------------------------------------------
const restoring = useFormSubmit()
async function restore(): Promise<void> {
  const { ok } = await restoring.run(async () => {
    try {
      await api.patch(path, { is_archived: false })
    } catch (cause) {
      if (isBehind(cause) && stillHere()) {
        await page.refresh()
        if (isAnswerLost(cause) && one.value && !one.value.is_archived) return
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  await page.refresh()
  toasts.success(t('cost_centers.archive.restored'))
  await keepFocusOn('[data-testid="add-log"]', '[data-testid="add-cost"]', '[data-testid="asset-edit"]')
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="!alone && canView" :to="localePath('/app/assets?show=all')" :label="t('cost_centers.title')" />
    <template v-if="!canView">
      <UiPageHeader :title="t('cost_centers.title')" />
      <SettingsNoAccess />
    </template>
    <UiSkeleton v-else-if="page.pending.value" shape="card" />
    <ContactRecordError v-else-if="!shown || !one" :error="page.error.value" :gone="t('cost_centers.gone')" @retry="retry" />
    <div v-else class="flex flex-col gap-[22px]" data-testid="asset">
      <UiPageHeader :title="one.name" :caption="[one.model, one.plate].filter(Boolean).join(' · ') || undefined" class="mb-0!">
        <template v-if="mayLog || maySpend" #actions>
          <UiButton v-if="mayLog" icon="fuel" data-testid="add-log" @click="logOpen = true">{{ t('cost_centers.log.action') }}</UiButton>
          <UiButton v-if="maySpend" :variant="mayLog ? 'secondary' : 'primary'" icon="plus" :to="localePath(`/app/transactions/new?type=expense&cost_center=${id}`)" data-testid="add-cost">{{ t(mayLog ? 'cost_centers.other_cost' : 'cost_centers.add_cost') }}</UiButton>
        </template>
      </UiPageHeader>

      <UiNotice v-if="page.stale.value" kind="attention" data-testid="stale">
        {{ t('contacts.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="page.refresh()">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>
      <UiNotice v-if="one.is_archived" data-testid="asset-archived">
        {{ t('cost_centers.archive.is') }}
        <p v-if="restoring.error.value" role="alert" class="mt-1 font-semibold text-danger">{{ restoring.error.value }}</p>
        <template v-if="one.can.update" #action><UiButton variant="secondary" size="sm" class="bg-ground!" :loading="restoring.pending.value" data-testid="asset-restore" @click="restore">{{ t('cost_centers.archive.restore') }}</UiButton></template>
      </UiNotice>

      <section v-if="costs" aria-live="polite" data-testid="asset-hero">
        <h2 class="text-body text-muted">{{ t(`cost_centers.cost.title.${showsFuel ? 'car' : 'other'}`) }}</h2>
        <AccountFigure v-bind="costs.cost" />
        <p class="text-body text-muted">{{ aboutCost }}</p>
      </section>

      <div v-if="showsFuel" class="grid grid-cols-2 gap-[14px] lg:grid-cols-3" data-testid="asset-tiles">
        <UiStatTile v-if="costs" :label="t('cost_centers.fuel.per_100')">
          <template v-if="costs.fuel.per_100_km">{{ litres(costs.fuel.per_100_km) }}</template>
          <span v-else class="block text-caption font-normal text-muted">{{ t(`cost_centers.fuel.missing.${costs.fuel.per_100_km_missing}`) }}</span>
        </UiStatTile>
        <UiStatTile v-if="costs" :label="t('cost_centers.fuel.per_km')">
          <UiMoney v-if="costs.fuel.cost_per_km" v-bind="costs.fuel.cost_per_km" class="max-w-full flex-wrap" />
          <span v-else class="block text-caption font-normal text-muted">{{ t(`cost_centers.fuel.missing.${costs.fuel.cost_per_km_missing}`) }}</span>
        </UiStatTile>
        <UiStatTile :label="t('cost_centers.odometer')" class="col-span-2 lg:col-span-1">
          <template v-if="one.odometer">{{ km(one.odometer.value) }}</template>
          <span v-else class="block text-caption font-normal text-muted">{{ t('cost_centers.fuel.no_odometer') }}</span>
        </UiStatTile>
      </div>

      <div class="grid items-start gap-[22px] lg:grid-cols-2">
        <div class="flex min-w-0 flex-col gap-[22px]">
          <AssetReminders :cost-center="one" :reminders="shown.reminders" :has-distance="showsFuel" :refresh="page.refresh" />
          <UiCard v-if="showsFuel" :title="t('cost_centers.log.title')" data-testid="asset-fuel">
            <template v-if="shown.logs.length || one.odometer" #action>
              <NuxtLink :to="localePath(`/app/assets/${id}/logs`)" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-logs">{{ t('work.see_all') }}</NuxtLink>
            </template>
            <AssetLogList v-if="shown.logs.length" :cost-center="one" :logs="shown.logs" :refresh="page.refresh" />
            <p v-else class="text-body text-muted" data-testid="no-fuel">{{ t('cost_centers.log.empty') }}</p>
          </UiCard>
        </div>
        <UiCard v-if="costs" :title="t('cost_centers.cost.where')" data-testid="asset-categories">
          <template v-if="costs.categories.length" #action>
            <NuxtLink :to="spentLink" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-costs">{{ t('work.see_all') }}</NuxtLink>
          </template>
          <ul v-if="costs.categories.length" class="flex flex-col gap-3.5">
            <li v-for="{ category, amount } in costs.categories" :key="category?.id ?? 'none'" class="flex flex-col gap-1.5">
              <p class="flex flex-wrap items-baseline justify-between gap-x-2.5">
                <bdi class="min-w-0 text-body break-words text-ink">{{ category?.name ?? t('transactions.no_category') }}</bdi>
                <UiMoney v-bind="amount" class="text-body font-bold text-ink" />
              </p>
              <WorkProgress :percent="percentOf(amount.amount, largest)" plain />
            </li>
          </ul>
          <p v-else class="text-body text-muted">{{ t('cost_centers.cost.where_empty') }}</p>
        </UiCard>
      </div>

      <div v-if="one.can.update || one.can.delete || alone" class="flex flex-wrap items-center gap-x-5 gap-y-1">
        <UiButton v-if="one.can.update || one.can.delete" variant="secondary" size="sm" icon="pencil" :to="localePath(`/app/assets/${id}/edit`)" data-testid="asset-edit">{{ t('common.edit') }}</UiButton>
        <UiButton v-if="alone && can('cost_centers.create')" variant="link" :to="localePath('/app/assets/new')" data-testid="add-asset">{{ t('cost_centers.add_another') }}</UiButton>
        <UiButton v-if="alone" variant="link" :to="localePath('/app/assets?show=archived')" data-testid="to-archive">{{ t('cost_centers.archive.title') }}</UiButton>
      </div>
      <AssetLogDialog v-model:open="logOpen" :cost-center="one" :full-before="shown.logs[0]?.is_full_tank ?? true" @saved="page.refresh()" @behind="page.refresh()" />
    </div>
  </div>
</template>
