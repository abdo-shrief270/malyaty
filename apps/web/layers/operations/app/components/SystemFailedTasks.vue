<script setup lang="ts">
import type { FailedTask, FailedTasksPage } from '../types/operations'
import type { ApiData } from '~/types/api'

// The background tasks that failed for good: try one or all again, or remove one. Some can only be removed. `changed` says that
// the figures of the page are of before.
const emit = defineEmits<{ changed: [] }>()

const { t } = useI18n()
const api = useAdminApi()
const labels = useAdminLabels()
const toasts = useToasts()
const { failedTask } = useTaskNames()

const PATH = '/system/failed-tasks'
const ASK_ALL = '[data-testid="check-again"]'
const list = useCursorList<FailedTask>((cursor) => api.get<FailedTasksPage>(PATH, { query: { cursor, limit: 25 } }))
defineExpose({ reload: list.reload })

const action = useAdminAction()
/** The task whose button was pressed, or `all`. */
const busyWith = ref<string | null>(null)
const lost = ref(false)
/** How many stayed after "Try all again". */
const left = ref<number | null>(null)
/** How many it left out, because they cannot be run again. */
const skipped = ref<number | null>(null)
/** One that can be tried again may be on a page that is not loaded yet. */
const canRetry = computed(() => list.hasMore.value || list.items.value.some((task) => task.can_retry))
const failure = computed(() => (lost.value ? t('operations.failed.lost') : action.error.value))

const without = (id: string): void => void (list.items.value = list.items.value.filter((task) => task.id !== id))

/** Runs a change. What is there now is asked for when its answer got lost. */
async function run<T>(key: string, about: string, request: () => Promise<T>) {
  busyWith.value = key
  lost.value = false
  left.value = null
  skipped.value = null
  let isGone = false
  const result = await action.run(async () => {
    try {
      return await request()
    } catch (cause) {
      lost.value = isAnswerLost(cause)
      isGone = isApiError(cause) && cause.status === 404
      // It could be when the list came.
      if (isApiError(cause) && cause.code === 'task_not_retryable') list.items.value = list.items.value.map((task) => (task.id === key ? { ...task, can_retry: false } : task))
      throw cause
    }
  }, about)
  busyWith.value = null
  if (lost.value) await list.reload()
  if (result.ok || lost.value || isGone) emit('changed')
  return { ...result, isGone }
}

/** A row that goes away: its button had the focus. */
async function leave(task: FailedTask, giveBack: () => Promise<void>): Promise<void> {
  without(task.id)
  if (!list.items.value.length && list.hasMore.value) await list.reload()
  await giveBack()
}

async function retry(task: FailedTask): Promise<void> {
  if (action.pending.value) return
  const giveBack = rowPlace('data-task-id', task.id, ASK_ALL)
  const { ok, isGone } = await run(task.id, t('operations.failed.about_retry', { name: failedTask(task.key) }), () => api.post(`${PATH}/${task.id}/retry`))
  if (ok) toasts.success(t('operations.failed.retried'))
  if (isGone) goneAlready()
  if (ok || isGone) await leave(task, giveBack)
  else await giveBack()
}
/** Somebody else was quicker, which is no error. */
function goneAlready(): void {
  action.clear()
  toasts.push(t('operations.failed.gone'), 'attention')
}

async function retryAll(): Promise<void> {
  if (action.pending.value) return
  const { ok, value } = await run('all', t('operations.failed.about_all'), async () => (await api.post<ApiData<{ retried: number; left: number; skipped: number }>>(`${PATH}/retry`)).data)
  if (ok) {
    if (value.retried) toasts.success(labels.plural('operations.failed.retried_count', value.retried))
    left.value = value.left || null
    skipped.value = value.skipped || null
    await list.reload()
  }
  await keepFocus('[data-testid="retry-all"]')
  await keepFocus(ASK_ALL)
}

const removing = ref(false)
const toRemove = shallowRef<FailedTask | null>(null)
function askToRemove(task: FailedTask): void {
  toRemove.value = task
  lost.value = false
  action.clear()
  removing.value = true
}
async function remove(): Promise<void> {
  const task = toRemove.value
  if (!task) return
  const giveBack = rowPlace('data-task-id', task.id, ASK_ALL)
  const { ok, isGone } = await run(task.id, t('operations.failed.about_remove', { name: failedTask(task.key) }), () => api.delete(`${PATH}/${task.id}`))
  if (isGone) goneAlready()
  // A lost answer is told over the list, which was asked for again.
  if (!ok && !isGone && !lost.value) return
  removing.value = false
  if (ok) toasts.success(t('operations.failed.removed'))
  if (ok || isGone) await leave(task, giveBack)
  else await giveBack()
}
</script>

<template>
  <UiCard :title="t('operations.failed.title')">
    <template v-if="canRetry" #action>
      <UiButton variant="secondary" size="sm" :loading="busyWith === 'all'" :disabled="action.pending.value" data-testid="retry-all" @click="retryAll">{{ t('operations.failed.retry_all') }}</UiButton>
    </template>
    <UiNotice v-if="failure && !removing" kind="danger" class="mb-3 bg-ground!" data-testid="failed-error">{{ failure }}</UiNotice>
    <UiNotice v-if="left" kind="attention" class="mb-3 bg-ground!" data-testid="failed-left">{{ labels.plural('operations.failed.left', left) }}</UiNotice>
    <UiNotice v-if="skipped" kind="attention" class="mb-3 bg-ground!" data-testid="failed-skipped">{{ labels.plural('operations.failed.skipped', skipped) }}</UiNotice>
    <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length" @retry="list.reload()">
      <template #empty><p class="text-body text-muted" data-testid="nothing-failed">{{ t('operations.failed.empty') }}</p></template>
      <UiList data-testid="failed-tasks">
        <UiListRow v-for="task in list.items.value" :key="task.id" :title="failedTask(task.key)" :data-task-id="task.id">
          <template #caption>
            {{ labels.recent(task.failed_at) }} · {{ t(`operations.failed.reasons.${task.reason}`) }}<template v-if="task.reason === 'other' && task.exception"> (<span class="ltr-run break-all">{{ task.exception }}</span>)</template>
            <span v-if="!task.can_retry" class="block">{{ t('operations.failed.final') }}</span>
          </template>
          <template #end>
            <UiButton v-if="task.can_retry" variant="secondary" size="sm" :loading="busyWith === task.id && !removing" :disabled="action.pending.value" data-testid="retry" @click="retry(task)">{{ t('operations.failed.retry') }}<span class="sr-only">: {{ failedTask(task.key) }}</span></UiButton>
            <UiButton variant="link" :disabled="action.pending.value" data-testid="remove" @click="askToRemove(task)">{{ t('operations.failed.remove') }}<span class="sr-only">: {{ failedTask(task.key) }}</span></UiButton>
          </template>
        </UiListRow>
      </UiList>
      <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="list.loadMore()" />
    </UiAsync>

    <UiConfirmDialog v-model:open="removing" :title="t('operations.failed.remove_title')" :message="t('operations.failed.remove_text')" :confirm-label="t('operations.failed.remove')" danger :pending="action.pending.value" :error="action.error.value" @confirm="remove">
      <p v-if="toRemove" class="text-body font-semibold break-words text-ink">{{ failedTask(toRemove.key) }} · {{ labels.recent(toRemove.failed_at) }}</p>
    </UiConfirmDialog>
  </UiCard>
</template>
