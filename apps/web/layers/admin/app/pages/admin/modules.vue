<script setup lang="ts">
import type { AdminModule, AdminModulesResult } from '#layers/admin/app/types/admin'
import type { Growth } from '#layers/analytics/app/types/analytics'
import type { ApiData, Locale } from '~/types/api'

// Every feature with how much it is used (GET /admin/modules), and the switch that stops one for everybody while something
// in it is broken. The switch for one workspace is on that workspace's page, and which plans include a feature is set on
// the plan.
const { t, locale } = useI18n()
const api = useAdminApi()
const labels = useAdminLabels()
const toasts = useToasts()
const { has } = useAdminSections()

useHead({ title: () => t('admin.nav.modules') })

const record = useRecord(() => api.get<AdminModulesResult>('/modules'))
const rows = computed(() => record.data.value?.data ?? [])
const total = computed(() => record.data.value?.meta.workspaces ?? 0)
// The API gives no list of all plans here. A core feature is in every one of them.
const plans = computed(() => [...new Set(rows.value.flatMap((module) => module.plans))])
// The one the admin reads first.
const languages = computed<Locale[]>(() => (locale.value === 'ar' ? ['ar', 'en'] : ['en', 'ar']))
const features = computed(() => rows.value.map((module) => module.key))
const paused = computed(() => rows.value.filter((module) => module.pause))

// Who used what is counted by another part of the API, so the page is there without it too.
const growth = useLoad(async () => (await api.get<ApiData<Growth>>('/growth', { query: { days: 7 } })).data, { immediate: has('growth') })
const people = computed(() => new Map(growth.data.value?.modules.map((module) => [module.key, module.people])))

const columns = computed(() => [
  { key: 'module', label: t('admin.modules.columns.module') },
  { key: 'enabled', label: t('admin.modules.columns.enabled') },
  ...(has('growth') ? [{ key: 'people', label: t('admin.modules.columns.people') }] : []),
  { key: 'on', label: t('admin.modules.columns.on') },
])

// --- stopping one and turning it on again -----------------------------------------------------------------------------
const pausing = useAdminChange(record.refresh)
const resuming = useAdminChange(record.refresh)
const targetKey = ref<string | null>(null)
const target = computed(() => rows.value.find((module) => module.key === targetKey.value) ?? null)
const dialogOpen = ref(false)
const busy = ref<string | null>(null)

/** The answer of a change is the one feature. */
function put(module: AdminModule): void {
  const now = record.data.value
  if (now) record.set({ ...now, data: now.data.map((row) => (row.key === module.key ? module : row)) })
}
const at = (key: string): string => `/modules/${encodeURIComponent(key)}/pause`

function ask(module: AdminModule): void {
  resuming.clear()
  pausing.clear()
  targetKey.value = module.key
  dialogOpen.value = true
}

async function pause(message: Record<Locale, string | null>): Promise<void> {
  const module = target.value
  if (!module) return
  const name = labels.moduleName(module.key)
  const wasPaused = module.pause !== null
  const { ok, value } = await pausing.run(() => api.post<ApiData<AdminModule>>(at(module.key), { message }), t(wasPaused ? 'admin.modules.words.title' : 'admin.modules.pause.title', { name }))
  if (!ok) return
  put(value.data)
  dialogOpen.value = false
  toasts.success(t(wasPaused ? 'admin.modules.words.done' : 'admin.modules.pause.done', { name }))
}

async function resume(module: AdminModule): Promise<void> {
  if (busy.value) return
  const name = labels.moduleName(module.key)
  busy.value = module.key
  const { ok, value } = await resuming.run(() => api.delete<ApiData<AdminModule>>(at(module.key)), t('admin.modules.resume.about', { name }))
  busy.value = null
  // Somebody else turned it on first, which is what was asked for.
  const isOnAlready = resuming.errorCode.value === 'not_found'
  if (!ok && !isOnAlready) return
  resuming.clear()
  if (value) put(value.data)
  else await record.refresh()
  toasts.success(t('admin.modules.resume.done', { name }))
}
</script>

<template>
  <div class="flex flex-col gap-[22px]">
    <UiPageHeader :title="t('admin.nav.modules')" :caption="t('admin.modules.text')" class="!mb-0" />
    <UiNotice v-if="record.stale.value" kind="attention" data-testid="stale">
      {{ t('admin.stale') }}
      <template #action><UiButton variant="secondary" size="sm" @click="record.refresh()">{{ t('states.retry') }}</UiButton></template>
    </UiNotice>
    <UiCard :aria-label="t('admin.nav.modules')">
      <UiNotice v-if="resuming.error.value" kind="danger" class="mb-3 bg-ground!" data-testid="resume-error">{{ resuming.error.value }}</UiNotice>
      <div v-if="has('growth') && growth.error.value" role="alert" class="mb-2 flex flex-wrap items-center gap-x-3 text-body text-ink" data-testid="people-error">
        {{ t('admin.modules.people_failed') }}
        <UiButton variant="link" class="-ms-1" @click="growth.reload()">{{ t('states.retry') }}</UiButton>
      </div>
      <UiAsync :pending="record.pending.value" :error="record.error.value" :empty="!rows.length" :empty-message="t('admin.modules.empty')" @retry="record.load()">
        <UiTable :columns="columns" :rows="rows" :row-key="(module) => module.key" :caption="t('admin.nav.modules')" data-testid="modules">
          <template #cell-module="{ row }">
            <div class="flex flex-col max-md:items-end max-md:text-end" :data-module="row.key">
              <span class="text-row text-ink">{{ labels.moduleName(row.key) }}</span>
              <AdminModuleDetails :module="row" :plans="plans" :total="total" :features="features" />
            </div>
          </template>
          <template #cell-enabled="{ row }"><span class="tabular-nums">{{ labels.count(row.workspaces_enabled) }}</span></template>
          <template #cell-people="{ row }">
            <span class="tabular-nums" :data-people="row.key">
              <template v-if="growth.data.value">{{ labels.count(people.get(row.key) ?? 0) }}</template>
              <template v-else><span aria-hidden="true">–</span><span class="sr-only">{{ growth.pending.value ? t('states.loading') : t('admin.modules.unknown') }}</span></template>
            </span>
          </template>
          <template #cell-on="{ row }">
            <UiStatus v-if="row.core">{{ t('features.state.core') }}</UiStatus>
            <UiSwitch
              v-else
              :model-value="!row.pause"
              :label="t('admin.modules.switch', { name: labels.moduleName(row.key) })"
              hide-label
              :loading="busy === row.key"
              :disabled="busy !== null && busy !== row.key"
              :data-testid="`switch-${row.key}`"
              @toggle="(on: boolean) => (on ? resume(row) : ask(row))"
            />
          </template>
        </UiTable>
      </UiAsync>
    </UiCard>

    <UiCard v-if="rows.length" :title="t('admin.modules.words.section')" data-testid="paused">
      <p v-if="!paused.length" class="text-body text-ink">{{ t(`admin.modules.standard.${locale}`) }}</p>
      <ul v-else class="divide-y divide-line">
        <li v-for="module in paused" :key="module.key" class="flex flex-col items-start gap-1.5 py-4 first:pt-0" :data-paused="module.key">
          <p class="text-row font-semibold text-ink">{{ labels.moduleName(module.key) }}</p>
          <p class="text-caption text-muted">{{ module.pause!.by ? t('admin.modules.paused_by', { when: labels.recent(module.pause!.since), name: isolate(module.pause!.by.name) }) : t('admin.modules.paused_since', { when: labels.recent(module.pause!.since) }) }}</p>
          <p v-for="language in languages" :key="language" class="w-full text-body break-words text-ink"><span class="text-caption text-muted">{{ t(`admin.modules.words.${language}`) }}: </span><bdi :lang="language">{{ module.pause!.message[language] }}</bdi></p>
          <UiButton variant="secondary" size="sm" class="mt-1 bg-ground!" :disabled="busy !== null" :data-testid="`words-${module.key}`" @click="ask(module)">{{ t('admin.modules.words.change') }}<span class="sr-only">: {{ labels.moduleName(module.key) }}</span></UiButton>
        </li>
      </ul>
      <p class="mt-3 text-caption text-muted">{{ t('admin.modules.words.text') }}</p>
    </UiCard>

    <AdminPauseDialog v-model:open="dialogOpen" :module="target" :pending="pausing.pending.value" :error="pausing.error.value" :field-error="pausing.fieldError" @confirm="pause" />
  </div>
</template>
