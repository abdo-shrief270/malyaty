<script setup lang="ts">
import type { AdminAi, AdminAiSettings } from '../../types/ai'
import type { ApiData } from '~/types/api'

// What Claude costs and what it is used for in a month (GET /admin/ai), and the stop for everybody. Nothing here says what
// anybody wrote to it.
const { t, te, locale } = useI18n()
const localePath = useLocalePath()
const api = useAdminApi()
const labels = useAdminLabels()

useHead({ title: () => t('claude.admin.title') })

// --- the month, in the address ----------------------------------------------------------------------------------------
const { filters } = useQueryFilters(['month'])
const running = ref(cairoMonth())
const month = computed(() => (isAiMonth(filters.month) && filters.month >= FIRST_AI_MONTH && filters.month < running.value ? filters.month : running.value))
const isRunning = computed(() => month.value === running.value)
const show = (next: string): void => void (filters.month = next === running.value ? '' : next)
// The month after this one is no button any more.
watch(month, () => void keepFocus('[data-testid="month"] button:not(:disabled)'))

// The settings are of now, whichever month is shown, and stay on screen while another one loads.
const settings = shallowRef<AdminAiSettings | null>(null)
/** What the running month cost, by the newest answer that says so. */
const runningCost = ref<number | null>(null)
/** What the limit counts of it, which is more when the price of some requests is not known. */
const spent = computed(() => settings.value?.counted_micros ?? runningCost.value)
let changes = 0
function setSettings(next: AdminAiSettings): void {
  changes += 1
  settings.value = next
}

// Only the latest question may change what the page knows, and by what it asked: another month may be open when it is answered.
let asked = 0
async function read(wanted: string | null): Promise<AdminAi> {
  const call = ++asked
  const before = changes
  const { data } = await api.get<ApiData<AdminAi>>('/ai', { query: { month: wanted ?? undefined } })
  if (call !== asked) return data
  // The API's calendar counts, also when a month began since the page opened.
  if (wanted === null) running.value = data.month
  // Something was changed meanwhile, and the answer may be of before.
  if (before === changes) settings.value = data.settings
  if (data.month === running.value) runningCost.value = data.total.cost_micros
  return data
}
const load = useLoad(() => read(isRunning.value ? null : month.value), { watch: [() => filters.month] })
const ai = load.data
/** For a new limit: what it is measured against, asked for when the running month is not the one on the screen. */
async function askSpent(): Promise<number | null> {
  if (ai.value?.month === running.value && !load.pending.value && !load.error.value) return spent.value
  try {
    const now = await read(null)
    return now.settings.counted_micros ?? now.total.cost_micros
  } catch {
    return null
  }
}
/** The end of a pause by the limit: a new month. */
const nextMonth = computed(() => formatAiDay(`${monthBeside(running.value, 1)}-01`, locale.value, { day: 'numeric', month: 'long' }))

// --- figures ------------------------------------------------------------------------------------------------------------
const total = computed(() => ai.value?.total)
const limit = computed(() => (isRunning.value ? (settings.value?.monthly_limit_micros ?? null) : null))
/** The month on the screen. In the running one it is what its limit counts. */
const cost = computed(() => (isRunning.value ? spent.value : null) ?? total.value?.cost_micros ?? 0)
const usedOfLimit = computed(() => (limit.value ? Math.min(100, Math.round((cost.value / limit.value) * 100)) : 0))
const share = (part: number, whole: number): string => new Intl.NumberFormat(intlLocale(locale.value), { style: 'percent', numberingSystem: 'latn', maximumFractionDigits: 1 }).format(whole ? part / whole : 0)
const perMessage = computed(() => (total.value?.messages ? formatMicros(Math.round(total.value.cost_micros / total.value.messages)) : null))

/** One that came later is shown by its key. */
const nameOfUse = (kind: string): string => (te(`claude.admin.uses.${kind}`) ? t(`claude.admin.uses.${kind}`) : kind)

const columns = computed(() => [
  { key: 'workspace', label: t('claude.admin.top.workspace') },
  { key: 'messages', label: t('claude.admin.top.messages') },
  { key: 'cost', label: t('claude.admin.cost') },
  { key: 'plan', label: t('claude.admin.top.plan') },
])
const isRtl = computed(() => locale.value === 'ar')
</script>

<template>
  <div class="flex flex-col gap-[22px]">
    <UiPageHeader :title="t('claude.admin.title')" class="!mb-0">
      <template #actions>
        <div class="flex items-center gap-2" role="group" :aria-label="t('claude.admin.month.label')" data-testid="month">
          <UiIconButton :icon="isRtl ? 'chevron-right' : 'chevron-left'" :label="t('claude.admin.month.before')" :disabled="month <= FIRST_AI_MONTH" class="disabled:opacity-40" data-testid="month-before" @click="show(monthBeside(month, -1))" />
          <p class="min-w-28 text-center text-body font-semibold text-ink" aria-live="polite">{{ formatAiMonth(month, locale) }}</p>
          <UiIconButton :icon="isRtl ? 'chevron-left' : 'chevron-right'" :label="t('claude.admin.month.after')" :disabled="isRunning" class="disabled:opacity-40" data-testid="month-after" @click="show(monthBeside(month, 1))" />
        </div>
      </template>
    </UiPageHeader>

    <UiNotice v-if="settings?.is_paused" kind="attention" :title="t(`claude.admin.paused.${settings.paused_because ?? 'off'}_title`)" data-testid="ai-paused">
      {{ t(`claude.admin.paused.${settings.paused_because ?? 'off'}_text`, { date: nextMonth }) }}
    </UiNotice>
    <UiNotice v-if="ai && !ai.is_configured" kind="attention" data-testid="no-key">{{ t('claude.admin.no_key') }}</UiNotice>

    <div class="grid items-start gap-[22px] xl:grid-cols-[3fr_2fr]">
      <UiSkeleton v-if="load.pending.value" shape="card" />
      <UiErrorState v-else-if="load.error.value || !ai" :error="load.error.value" @retry="load.reload()" />
      <div v-else class="flex min-w-0 flex-col gap-1" data-testid="ai-total">
        <p class="text-body text-muted">{{ isRunning ? t('claude.admin.spent') : t('claude.admin.spent_in', { month: formatAiMonth(ai.month, locale) }) }}</p>
        <p class="text-hero text-ink max-lg:text-[2.75rem]"><span class="ltr-run">{{ formatMicros(cost) }}</span></p>
        <p class="text-body text-muted">
          <template v-if="limit">{{ t('claude.admin.of_limit', { limit: labels.dollars(limit, { short: true }) }) }} </template>
          <template v-else-if="isRunning && settings">{{ t('claude.admin.no_limit') }} </template>
          {{ t('claude.admin.estimate') }}
        </p>
        <div v-if="limit" role="progressbar" class="mt-2 h-2 max-w-[520px] overflow-hidden rounded-full bg-line" :aria-label="t('claude.admin.limit_used')" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="usedOfLimit">
          <div class="h-full rounded-full" :class="usedOfLimit >= 80 ? 'bg-attention' : 'bg-primary'" :style="{ width: `${usedOfLimit}%` }" />
        </div>
        <p v-if="ai.total.unpriced_calls" class="mt-2 text-caption font-semibold text-attention" data-testid="unpriced">{{ t(`claude.admin.unpriced${isRunning && settings?.counted_micros ? '_counted' : ''}`, { count: labels.count(ai.total.unpriced_calls) }) }}</p>
      </div>
      <AiLimits v-if="settings" :settings="settings" :ask-spent="askSpent" @changed="setSettings" @lost="load.reload()" />
    </div>

    <template v-if="load.pending.value">
      <UiSkeleton shape="tiles" :count="4" />
      <UiSkeleton shape="card" />
    </template>
    <template v-else-if="ai && total && !load.error.value">
      <div class="grid grid-cols-2 gap-3.5 lg:grid-cols-4" data-testid="ai-tiles">
        <UiStatTile :label="t('claude.admin.tiles.messages')" :value="labels.count(total.messages)" />
        <UiStatTile :label="t('claude.admin.tiles.people')" :value="labels.count(total.people)" />
        <UiStatTile :label="t('claude.admin.tiles.one')"><span v-if="perMessage" class="ltr-run">{{ perMessage }}</span><template v-else>{{ t('claude.admin.tiles.nothing') }}</template></UiStatTile>
        <UiStatTile :label="t('claude.admin.tiles.failed')">
          {{ share(total.failed, total.messages) }}
          <span class="block text-caption font-normal text-muted">{{ t('claude.admin.tiles.failed_count', { count: labels.count(total.failed) }) }}</span>
        </UiStatTile>
      </div>

      <UiCard v-if="!total.calls" :title="t('claude.admin.days.title')"><UiEmptyState :message="t('claude.admin.empty')" /></UiCard>
      <template v-else>
        <UiCard :title="t('claude.admin.days.title')"><AiDailyCost :month="ai.month" :days="ai.days" /></UiCard>

        <div class="grid items-start gap-[22px] xl:grid-cols-[3fr_2fr]">
          <UiCard :title="t('claude.admin.top.title')">
            <UiEmptyState v-if="!ai.workspaces.length" :message="t('claude.admin.top.empty')" />
            <UiTable v-else :columns="columns" :rows="ai.workspaces" :row-key="(row) => row.workspace.id" :caption="t('claude.admin.top.title')" data-testid="ai-workspaces">
              <template #cell-workspace="{ row }">
                <span class="inline-flex min-w-0 flex-col max-md:items-end max-md:text-end">
                  <NuxtLink :to="localePath(`/admin/workspaces/${row.workspace.id}`)" class="font-semibold break-words text-primary hover:text-primary-strong hover:underline"><bdi>{{ row.workspace.name }}</bdi></NuxtLink>
                  <span class="text-caption break-words text-muted"><bdi>{{ row.owner.name }}</bdi><template v-if="row.plan"> · <bdi>{{ row.plan.name }}</bdi></template></span>
                </span>
              </template>
              <template #cell-messages="{ row }"><span class="tabular-nums">{{ labels.count(row.used) }}</span></template>
              <template #cell-cost="{ row }"><span class="ltr-run tabular-nums">{{ formatMicros(row.cost_micros) }}</span></template>
              <template #cell-plan="{ row }"><span class="tabular-nums">{{ row.limit === null ? t('admin.limits.unlimited') : t('claude.admin.top.of', { used: labels.count(row.used), limit: labels.count(row.limit) }) }}</span></template>
            </UiTable>
          </UiCard>

          <div class="flex min-w-0 flex-col gap-[22px]">
            <UiCard :title="t('claude.admin.uses.title')">
              <ul class="flex flex-col gap-4" data-testid="ai-uses">
                <li v-for="use in ai.kinds" :key="use.kind" class="flex flex-col gap-1.5" :data-use="use.kind">
                  <p class="flex items-baseline justify-between gap-4 text-body">
                    <span class="text-ink">{{ nameOfUse(use.kind) }}</span>
                    <span class="text-muted tabular-nums"><span class="ltr-run font-bold text-ink">{{ formatMicros(use.cost_micros) }}</span> · {{ share(use.cost_micros, total.cost_micros) }}</span>
                  </p>
                  <span class="block h-2 overflow-hidden rounded-full bg-line" aria-hidden="true"><span class="block h-full rounded-full bg-primary" :style="{ width: `${total.cost_micros ? (use.cost_micros / total.cost_micros) * 100 : 0}%` }" /></span>
                </li>
              </ul>
            </UiCard>
            <UiCard :title="t('claude.admin.failures.title')">
              <p v-if="!ai.failures.length" class="text-body text-muted">{{ t('claude.admin.failures.none') }}</p>
              <dl v-else class="divide-y divide-line text-body" data-testid="ai-failures">
                <div v-for="failure in ai.failures" :key="failure.reason" class="flex justify-between gap-4 py-2.5">
                  <dt class="text-muted">{{ t(`claude.admin.failures.${failure.reason}`) }}</dt>
                  <dd class="font-bold text-ink tabular-nums">{{ labels.count(failure.count) }}</dd>
                </div>
              </dl>
            </UiCard>
          </div>
        </div>
      </template>
    </template>
    <p class="text-caption text-muted">{{ t('claude.admin.privacy') }}</p>
  </div>
</template>
