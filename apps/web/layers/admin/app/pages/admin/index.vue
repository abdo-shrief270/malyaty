<script setup lang="ts">
import type { AdminAuditEntry, AdminSection, AdminUser } from '#layers/admin/app/types/admin'
import type { ClaudeNow, FailedTasks, NearLimit } from '#layers/admin/app/types/overview'
import type { Growth } from '#layers/analytics/app/types/analytics'
import type { ApiData, ApiPage } from '~/types/api'

// The start page of the panel: how many people there are, what Claude costs, and what needs the admin. Every part asks for
// itself and only for a section the API sent, so one that fails leaves the others as they are.
const { t } = useI18n()
const localePath = useLocalePath()
const api = useAdminApi()
const labels = useAdminLabels()
const { has, linkTo } = useAdminSections()
const range = useAdminRange()

useHead({ title: () => t('admin.nav.overview') })

function only<T>(section: AdminSection, load: () => Promise<T>, watch: Ref[] = []) {
  return useLoad(load, { immediate: has(section), watch: has(section) ? watch : [] })
}

const growth = only('growth', async () => (await api.get<ApiData<Growth>>('/growth', { query: { days: range.days.value } })).data, [range.days])
const claude = only('ai', async () => (await api.get<ApiData<ClaudeNow>>('/ai')).data)
const feedback = only('feedback', useFeedbackSummary().load)
const tasks = only('system', () => api.get<FailedTasks>('/system/failed-tasks', { query: { limit: 1 } }))
const limits = only('workspaces', async () => (await api.get<ApiData<NearLimit>>('/workspaces/near-limit')).data)
const users = only('users', async () => (await api.get<ApiPage<AdminUser>>('/users', { query: { limit: 3 } })).data)
const entries = only('audit_log', async () => (await api.get<ApiPage<AdminAuditEntry>>('/audit-log', { query: { limit: 3 } })).data)

const people = computed(() => {
  if (!growth.data.value) return null
  const { users: all, active, steps } = growth.data.value
  const step = (key: string): number => steps.find((item) => item.key === key)?.count ?? 0
  const joined = step('signed_up')
  return {
    total: labels.count(all.total),
    joined: t('admin.overview.new_in', { count: labels.count(all.new), range: range.name.value }),
    week: labels.count(active.week),
    share: t('admin.overview.of_all', { percent: labels.percent(active.share) }),
    started: joined ? labels.percent((step('first_transaction') / joined) * 100) : '–',
    startedNote: joined ? t('admin.overview.recorded') : t('admin.overview.nobody_new'),
    summary: t('admin.overview.new_and_before', { count: labels.count(all.new), range: range.name.value, before: labels.count(all.new_before), days: range.days.value }),
  }
})

const limit = computed(() => claude.data.value?.settings.monthly_limit_micros ?? null)
/** As the limit counts it. */
const claudeCost = computed(() => claude.data.value?.settings.counted_micros ?? claude.data.value?.total.cost_micros ?? 0)

const sources = useAttention()
// What may need the admin. A later source is one more entry here (useAttention()).
const attention = computed(() => [
  ...(has('feedback') ? [sources.messages(feedback)] : []),
  ...(has('system') ? [sources.tasks(tasks)] : []),
  ...(has('ai') ? [sources.claude(claude)] : []),
  ...(has('workspaces') ? [sources.limits(limits)] : []),
])
</script>

<template>
  <div class="flex flex-col gap-[22px]">
    <UiPageHeader :title="t('admin.nav.overview')" :caption="labels.today()" class="!mb-0">
      <template v-if="has('growth')" #actions><AdminChips v-model="range.chosen.value" :label="t('admin.range.label')" name="range" :options="range.options.value" /></template>
    </UiPageHeader>

    <section v-if="has('growth') || has('ai')" :aria-label="t('admin.overview.figures')" class="grid grid-cols-2 gap-3.5 lg:grid-cols-4" data-testid="figures">
      <div v-if="has('growth') && growth.error.value" class="col-span-2 rounded-tile bg-surface px-[18px] py-3 lg:col-span-3"><UiErrorState :error="growth.error.value" @retry="growth.reload()" /></div>
      <template v-else-if="has('growth')">
        <AdminTile :label="t('admin.overview.users')" :pending="!people || growth.pending.value" :value="people?.total" :note="people?.joined" />
        <AdminTile :label="t('admin.overview.week')" :pending="!people || growth.pending.value" :value="people?.week" :note="people?.share" />
        <AdminTile :label="t('admin.overview.started')" :pending="!people || growth.pending.value" :value="people?.started" :note="people?.startedNote" />
      </template>
      <AdminTile
        v-if="has('ai')"
        :label="t('admin.overview.claude')"
        :pending="claude.pending.value"
        :error="claude.error.value"
        :value="labels.dollars(claudeCost)"
        :note="limit === null ? t('admin.overview.claude_no_limit') : t('admin.overview.claude_limit', { limit: labels.dollars(limit, { short: true }) })"
        data-testid="claude-tile"
        @retry="claude.reload()"
      />
    </section>

    <div class="grid items-start gap-[22px]" :class="{ 'xl:grid-cols-[3fr_2fr]': has('growth') && attention.length }">
      <UiCard v-if="has('growth')" :title="t('admin.overview.new_users')" :description="growth.pending.value ? undefined : people?.summary">
        <template v-if="linkTo('growth')" #action><UiButton variant="link" class="-mx-1 -mt-1" :to="linkTo('growth')!" data-testid="see-growth">{{ t('admin.overview.see_growth') }}</UiButton></template>
        <UiAsync :pending="growth.pending.value" :error="growth.error.value" skeleton="card" @retry="growth.reload()">
          <SignupsChart :days="growth.data.value?.signups ?? []" />
        </UiAsync>
      </UiCard>
      <AdminAttention v-if="attention.length" :sources="attention" />
    </div>

    <div class="grid items-start gap-[22px] xl:grid-cols-2">
      <UiCard v-if="has('users')" :title="t('admin.overview.newest_users')">
        <template #action><UiButton variant="link" class="-mx-1 -mt-1" :to="localePath('/admin/users')">{{ t('admin.see_all') }}</UiButton></template>
        <UiAsync :pending="users.pending.value" :error="users.error.value" :empty="!users.data.value?.length" :empty-message="t('admin.users.empty')" @retry="users.reload()">
          <UiList data-testid="newest-users">
            <UiListRow v-for="user in users.data.value ?? []" :key="user.id">
              <template #title><AdminPerson :user="user" /></template>
              <template #end><span class="text-caption text-muted">{{ labels.recent(user.created_at) }}</span></template>
            </UiListRow>
          </UiList>
        </UiAsync>
      </UiCard>

      <UiCard v-if="has('audit_log')" :title="t('admin.overview.latest_changes')">
        <template #action><UiButton variant="link" class="-mx-1 -mt-1" :to="localePath('/admin/audit-log')">{{ t('admin.see_all') }}</UiButton></template>
        <UiAsync :pending="entries.pending.value" :error="entries.error.value" :empty="!entries.data.value?.length" :empty-message="t('admin.audit.empty')" @retry="entries.reload()">
          <AdminAuditList :entries="entries.data.value ?? []" short />
        </UiAsync>
      </UiCard>
    </div>
  </div>
</template>
