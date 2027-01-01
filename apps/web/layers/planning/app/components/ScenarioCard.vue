<script setup lang="ts">
import type { Scenario } from '../types/planning'
import type { Scenarios } from '../composables/useScenarios'

// "What if?": what the member tried and kept. One at a time can be in the chart above; only they see them.
const props = defineProps<{ scenarios: Scenarios; currency: string | null; months: number }>()
const emit = defineEmits<{ choose: [id: string] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const toasts = useToasts()
const form = useFormSubmit()
const stillHere = useStillHere()
const { outcomeText, ignoredText, monthText } = useScenarioText()

const list = computed(() => props.scenarios.list)
const all = computed(() => list.value.data.value ?? [])
const chosenId = computed(() => props.scenarios.chosen.value?.id ?? '')

/** "from February" says what the name often leaves out. */
function startOf({ adjustments }: Scenario): string | null {
  const [only] = adjustments
  return adjustments.length === 1 && only?.type === 'change_item' ? t('planning.from', { month: monthText(only.from) }) : null
}
function captionOf(scenario: Scenario): string {
  const { outcome, adjustments } = scenario
  if (!outcome) return startOf(scenario) ?? ''
  const without = ignoredText(outcome)
  return [startOf(scenario), outcome.ignored.length < adjustments.length ? outcomeText(outcome) : null, ...without].filter(Boolean).join(' · ')
}

const isOpen = ref(false)
const editing = shallowRef<Scenario | null>(null)
function open(scenario: Scenario | null): void {
  editing.value = scenario
  isOpen.value = true
}
async function saved(now: Scenario): Promise<void> {
  toasts.success(t('planning.saved'))
  // What it comes to is only in the list.
  await props.scenarios.refresh()
  if (stillHere()) emit('choose', now.id)
}

const leaving = shallowRef<Scenario | null>(null)
const isAsking = ref(false)
function askToDelete(): void {
  leaving.value = editing.value
  isOpen.value = false
  form.clear()
  isAsking.value = true
}
async function remove(): Promise<void> {
  const { id } = leaving.value!
  const wasChosen = chosenId.value === id
  const giveBack = rowPlace('data-scenario', id, '[data-testid="try-else"]')
  const { ok } = await form.run(async () => {
    try {
      await api.delete(`/scenarios/${id}`)
    } catch (cause) {
      if (isApiError(cause) && cause.status === 404) return
      if (!isAnswerLost(cause)) throw cause
      await list.value.refresh()
      if (all.value.some((scenario) => scenario.id === id) || list.value.stale.value) throw cause
    }
  })
  if (!ok || !stillHere()) return
  isAsking.value = false
  if (wasChosen) emit('choose', '')
  list.value.set(all.value.filter((scenario) => scenario.id !== id))
  await giveBack()
}
async function retry(): Promise<void> {
  await list.value.load()
  await keepFocus('[data-testid="try-else"]')
}
</script>

<template>
  <UiCard :title="t('planning.title')" :description="t('planning.text')" data-testid="what-if">
    <UiAsync :pending="list.pending.value && !all.length" :error="list.error.value" @retry="retry">
      <UiNotice v-if="list.stale.value" kind="attention" data-testid="scenarios-stale">
        {{ t('contacts.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="scenarios.refresh()">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>
      <ul v-if="all.length" class="divide-y divide-line">
        <li v-for="scenario in all" :key="scenario.id" class="flex items-center gap-3 py-2.5" :data-scenario="scenario.id">
          <div class="min-w-0 flex-1">
            <p class="text-row wrap-anywhere text-ink"><bdi>{{ scenario.name }}</bdi></p>
            <p v-if="captionOf(scenario)" class="text-caption text-muted" data-testid="scenario-outcome">{{ captionOf(scenario) }}</p>
          </div>
          <UiIconButton v-if="scenario.can.update || scenario.can.delete" icon="pencil" :label="t('planning.change_of', { name: isolate(scenario.name) })" data-testid="scenario-change" @click="open(scenario)" />
          <UiSwitch :model-value="scenario.id === chosenId" :label="t('planning.show_of', { name: isolate(scenario.name) })" hide-label data-testid="scenario-switch" @toggle="emit('choose', $event ? scenario.id : '')" />
        </li>
      </ul>
      <p v-else class="py-2 text-body text-muted" data-testid="no-scenarios">{{ t('planning.empty') }}</p>
      <UiButton variant="secondary" icon="plus" class="mt-3" data-testid="try-else" @click="open(null)">{{ t(all.length ? 'planning.try_else' : 'planning.try_first') }}</UiButton>
    </UiAsync>
    <ScenarioDialog v-if="currency" v-model:open="isOpen" :scenario="editing" :currency="currency" :months="months" @saved="saved" @behind="scenarios.refresh()" @delete="askToDelete" />
    <UiConfirmDialog v-model:open="isAsking" :title="t('planning.delete.title', { name: isolate(leaving?.name) })" :message="t('planning.delete.text')" :confirm-label="t('common.delete')" danger :pending="form.pending.value" :error="form.error.value" @confirm="remove" />
  </UiCard>
</template>
