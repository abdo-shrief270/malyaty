<script setup lang="ts">
import type { AdminUsage, AdminWorkspaceDetail } from '#layers/admin/app/types/admin'
import type { ApiData } from '~/types/api'

// Gives one workspace more than its plan (PUT /admin/workspaces/{id}/allowances/{metric}): of what, how much, until when and
// why. What was given before is in the fields, because giving again replaces it.
const metric = defineModel<string>('metric', { required: true })
const props = defineProps<{ workspace: AdminWorkspaceDetail; /** The rows more of can be given. */ rows: AdminUsage[]; refresh: () => Promise<unknown> }>()
const emit = defineEmits<{ given: [workspace: AdminWorkspaceDetail]; close: [] }>()

const UNITS = ['megabyte', 'gigabyte'] as const
const REASON_MAX = 200

const { t } = useI18n()
const api = useAdminApi()
const labels = useAdminLabels()
const toasts = useToasts()
const change = useAdminChange(() => props.refresh())
const element = useTemplateRef<HTMLFormElement>('element')

const row = computed(() => props.rows.find((item) => item.metric === metric.value))
const isSize = computed(() => labels.isSize(metric.value))
interface Draft { amount: string; unit: string; until: string; reason: string }
const saved = computed<Draft>(() => {
  const allowance = row.value?.allowance
  if (!allowance) return { amount: '', unit: 'megabyte', until: '', reason: '' }
  const size = isSize.value ? splitSize(allowance.amount, UNITS) : null
  return { amount: size?.text ?? String(allowance.amount), unit: size?.unit ?? 'megabyte', until: allowance.until ?? '', reason: allowance.reason }
})
const draft = reactive<Draft>({ ...saved.value })
const isDirty = computed(() => (Object.keys(draft) as (keyof Draft)[]).some((key) => key !== 'unit' && draft[key].trim() !== saved.value[key]) || (draft.amount !== '' && draft.unit !== saved.value.unit))
// Something else was chosen, or the page was asked for again: what nobody typed in follows.
watch(saved, (now, before) => {
  for (const key of Object.keys(draft) as (keyof Draft)[]) if (draft[key].trim() === before[key]) draft[key] = now[key]
})
watch(isSize, () => Object.assign(draft, { amount: saved.value.amount, unit: saved.value.unit }))

const guard = useUnsavedGuard(() => (isDirty.value || isDateHalfTyped(element.value, 'until')) && !change.pending.value)
const cancel = (): void => void guard.attempt(() => emit('close'))

// Makes the field anew: what is half typed in it is known to the browser alone.
const dayKey = ref(0)
/** "Change" of a row was pressed while this is open. What is typed for another one goes only after a question. */
async function turnTo(next: string): Promise<void> {
  if (next !== metric.value) {
    let isLeft = false
    await guard.attempt(() => {
      isLeft = true
      // As nobody typed in it, it follows what is chosen.
      Object.assign(draft, saved.value)
      isTried.value = false
      dayKey.value += 1
      change.clear()
      metric.value = next
    })
    if (!isLeft) return
    await nextTick()
  }
  element.value?.querySelector<HTMLElement>('[name="amount"]')?.focus()
}
defineExpose({ turnTo, isSaving: change.pending })

const today = computed(() => todayIn(props.workspace.timezone))
const amount = computed(() => (isSize.value ? parseSize(draft.amount, draft.unit as SizeUnit) : parseCount(draft.amount)))
// What is wrong is said after the first try, and goes away as it is put right.
const isTried = ref(false)
const isHalfTyped = ref(false)
watch(() => draft.until, () => (isHalfTyped.value = false))
const problems = computed(() => {
  const found: Partial<Record<'amount' | 'until' | 'reason', string>> = {}
  if (!draft.amount.trim()) found.amount = t('admin.required')
  else if (!amount.value) found.amount = t(isSize.value ? 'admin.workspaces.give.size_invalid' : 'admin.workspaces.give.amount_invalid')
  if (isHalfTyped.value) found.until = t('admin.half_date')
  else if (draft.until && draft.until < today.value) found.until = t('admin.workspaces.give.until_past')
  if (!draft.reason.trim()) found.reason = t('admin.required')
  return found
})
const problemOf = (field: 'amount' | 'until' | 'reason'): string | undefined => (isTried.value ? problems.value[field] : undefined) ?? change.fieldError(field)

const metricOptions = computed(() => props.rows.map((item) => ({ value: item.metric, label: labels.metricName(item.metric) })))
const unitOptions = computed(() => UNITS.map((unit) => ({ value: unit, label: t(`admin.units.${unit}`) })))
const amountLabel = computed(() => t(metric.value === 'ai_credits' ? 'admin.workspaces.give.amount_month' : isSize.value ? 'admin.workspaces.give.amount_size' : 'admin.workspaces.give.amount'))

async function toFirstError(): Promise<void> {
  await nextTick()
  element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
}

async function give(): Promise<void> {
  if (change.pending.value) return
  isTried.value = true
  isHalfTyped.value = isDateHalfTyped(element.value, 'until')
  if (Object.keys(problems.value).length) return toFirstError()
  const what = labels.metricName(metric.value)
  const body = { amount: amount.value, until: draft.until || null, reason: draft.reason.trim() }
  const { ok, value } = await change.run(
    () => api.put<ApiData<AdminWorkspaceDetail>>(`/workspaces/${encodeURIComponent(props.workspace.id)}/allowances/${encodeURIComponent(metric.value)}`, body),
    t('admin.workspaces.give.about', { metric: what, name: isolate(props.workspace.name) }),
  )
  if (!ok) return toFirstError()
  const limit = value.data.usage.find((item) => item.metric === metric.value)?.limit
  emit('given', value.data)
  await nextTick()
  // What was typed is saved, so nothing asks about it when the form goes away.
  Object.assign(draft, saved.value)
  toasts.success(t('admin.workspaces.give.done', { metric: what, name: isolate(props.workspace.name), limit: isolate(labels.limitText(metric.value, limit ?? null)) }))
  emit('close')
}

onMounted(() => element.value?.querySelector<HTMLElement>(row.value?.allowance ? '[name="amount"]' : '[name="metric"]')?.focus())
</script>

<template>
  <UiCard :title="t('admin.workspaces.give.title')" :description="t('admin.workspaces.give.text')" data-testid="give">
    <form ref="element" class="flex flex-col gap-3.5" novalidate autocomplete="off" @submit.prevent="give">
      <div class="grid items-start gap-3.5 sm:grid-cols-2 lg:grid-cols-[5fr_4fr_4fr]">
        <UiSelect v-model="metric" name="metric" :label="t('admin.workspaces.give.what')" :options="metricOptions" :disabled="change.pending.value" />
        <div class="flex items-start gap-2">
          <UiInput v-model="draft.amount" class="min-w-0 flex-1" name="amount" inputmode="decimal" dir="ltr" required :label="amountLabel" :error="problemOf('amount')" />
          <UiSelect v-if="isSize" v-model="draft.unit" class="w-24 shrink-0" name="unit" :label="t('admin.limits.unit')" :options="unitOptions" />
        </div>
        <AdminDateInput :key="dayKey" v-model="draft.until" name="until" :label="t('admin.workspaces.give.until')" :min="today" :hint="t('admin.workspaces.give.until_hint')" :error="problemOf('until')" />
      </div>
      <UiInput v-model="draft.reason" name="reason" dir="auto" required :maxlength="REASON_MAX" :label="t('admin.workspaces.give.why')" :error="problemOf('reason')" />
      <p v-if="row?.allowance" class="text-caption text-muted" data-testid="replaces">{{ t('admin.workspaces.give.replaces') }}</p>
      <UiNotice v-if="change.error.value" kind="danger" class="bg-ground!" data-testid="give-error">{{ change.error.value }}</UiNotice>
      <div class="flex flex-wrap gap-3.5">
        <UiButton type="submit" :loading="change.pending.value" data-testid="give-it">{{ t(row?.allowance ? 'admin.workspaces.give.save' : 'admin.workspaces.give.action') }}</UiButton>
        <UiButton variant="secondary" class="bg-ground!" :disabled="change.pending.value" data-testid="give-cancel" @click="cancel">{{ t('common.cancel') }}</UiButton>
      </div>
    </form>
    <UnsavedQuestion :guard="guard" />
  </UiCard>
</template>
