<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Goal } from '../../../../types/goals'

// One goal: how much of it is there, what it takes, and what was put in.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const stillHere = useStillHere()
const { isReached, about } = useGoalText()

const id = String(route.params.id)
const canView = computed(() => can('goals.view'))
const goal = useRecord<Goal | null>(async () => (canView.value ? (await api.get<ApiData<Goal>>(`/goals/${id}`)).data : null))
const shown = computed(() => goal.data.value)
useHead({ title: () => shown.value?.name ?? t('goals.title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(): Promise<void> {
  await goal.load()
  await giveFocusBack()
}

const contributions = useTemplateRef<{ reload: () => Promise<void> }>('contributions')
const refresh = async (): Promise<void> => void (await Promise.all([goal.refresh(), contributions.value?.reload()]))

const putOpen = ref(false)
watch(putOpen, (isOpen) => {
  if (!isOpen) void keepFocusOn('[data-testid="put-aside"]', '[data-testid="goal-edit"]')
})
function onSaved(now: Goal): void {
  goal.set(now)
  toasts.success(t(isReached(now) ? 'goals.put.reached' : 'goals.put.done', { name: isolate(now.name) }))
  void contributions.value?.reload()
}

const restoring = useFormSubmit()
async function restore(): Promise<void> {
  const { ok, value } = await restoring.run(async () => {
    try {
      return (await api.patch<ApiData<Goal>>(`/goals/${id}`, { is_archived: false })).data
    } catch (cause) {
      if (isBehind(cause) && stillHere()) {
        await goal.refresh()
        if (isAnswerLost(cause) && shown.value && shown.value.status !== 'archived') return shown.value
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  goal.set(value)
  toasts.success(t('goals.archive.restored'))
  await keepFocus('[data-testid="put-aside"]')
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView" :to="localePath('/app/goals')" :label="t('goals.title')" />
    <template v-if="!canView">
      <UiPageHeader :title="t('goals.title')" />
      <SettingsNoAccess />
    </template>
    <UiSkeleton v-else-if="goal.pending.value" shape="card" />
    <ContactRecordError v-else-if="!shown" :error="goal.error.value" :gone="t('goals.gone')" @retry="retry" />
    <div v-else class="flex flex-col gap-[22px]" data-testid="goal">
      <UiPageHeader :title="shown.name" class="mb-0!">
        <template #actions>
          <UiButton v-if="shown.can.contribute" icon="plus" data-testid="put-aside" @click="putOpen = true">{{ t('goals.put_aside') }}</UiButton>
          <UiButton v-if="shown.can.update || shown.can.delete" variant="secondary" icon="pencil" :to="localePath(`/app/goals/${id}/edit`)" data-testid="goal-edit">{{ t('common.edit') }}</UiButton>
        </template>
      </UiPageHeader>

      <UiNotice v-if="goal.stale.value" kind="attention" data-testid="stale">
        {{ t('contacts.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="refresh">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>
      <UiNotice v-if="shown.status === 'archived'" data-testid="goal-archived">
        {{ t('goals.archive.is') }}
        <p v-if="restoring.error.value" role="alert" class="mt-1 font-semibold text-danger">{{ restoring.error.value }}</p>
        <template v-if="shown.can.update" #action><UiButton variant="secondary" size="sm" class="bg-ground!" :loading="restoring.pending.value" data-testid="goal-restore" @click="restore">{{ t('goals.archive.restore') }}</UiButton></template>
      </UiNotice>

      <section aria-live="polite" data-testid="goal-hero">
        <h2 class="text-body text-muted">{{ t('goals.saved') }}</h2>
        <AccountFigure v-bind="shown.saved" />
        <p class="text-body text-muted">{{ about(shown) }}</p>
        <UiStatus v-if="isReached(shown)" kind="positive">{{ t('goals.reached') }}</UiStatus>
      </section>
      <WorkProgress class="h-3!" :percent="Math.min(100, shown.percent)" :plain="!isReached(shown)" />

      <div class="grid grid-cols-2 gap-[14px] lg:grid-cols-3" data-testid="goal-tiles">
        <UiStatTile v-if="!isReached(shown)" :label="t('goals.missing')"><UiMoney v-bind="shown.missing" class="max-w-full flex-wrap" /></UiStatTile>
        <UiStatTile v-if="!isReached(shown) && shown.suggested_monthly && shown.months_left" :label="t('goals.each_month')"><UiMoney v-bind="shown.suggested_monthly" class="max-w-full flex-wrap" /></UiStatTile>
        <UiStatTile v-if="shown.account" :label="t('goals.kept_in')">
          <NuxtLink v-if="can('accounts.view')" :to="localePath(`/app/accounts/${shown.account.id}`)" class="touch-area text-section break-words hover:text-primary"><bdi>{{ shown.account.name }}</bdi></NuxtLink>
          <bdi v-else class="text-section break-words">{{ shown.account.name }}</bdi>
        </UiStatTile>
      </div>

      <GoalContributions ref="contributions" :goal-id="id" @changed="goal.refresh()" />
      <GoalContributionDialog v-model:open="putOpen" :goal="shown" @saved="onSaved" @behind="refresh" />
    </div>
  </div>
</template>
