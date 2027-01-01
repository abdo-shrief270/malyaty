<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { AssetReminder, CostCenter } from '../types/cost-centers'

// What is to be remembered about a car or another thing, the nearest first, with everything that can be done about it. What is done
// for good waits behind its own button.
//
//   hasDistance   it has an odometer, so something can be due at one
//   refresh       asks for the page again after a change
const props = defineProps<{ costCenter: CostCenter; reminders: AssetReminder[]; hasDistance: boolean; refresh: () => Promise<void> }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const stillHere = useStillHere()
const { dueText } = useAssetText()

const mayAdd = computed(() => can('cost_centers.create') && !props.costCenter.is_archived)
const path = computed(() => `/cost-centers/${props.costCenter.id}/reminders`)

// --- what is done -----------------------------------------------------------------------------------------------------------
const showsDone = ref(false)
const done = useLoad(async () => (await api.get<ApiData<AssetReminder[]>>(path.value)).data.filter((reminder) => reminder.state === 'done'), { immediate: false })
function toggleDone(): void {
  showsDone.value = !showsDone.value
  if (showsDone.value) void done.reload()
}
async function changed(): Promise<void> {
  await Promise.all([props.refresh(), showsDone.value ? done.reload() : null])
}

// --- one of them ------------------------------------------------------------------------------------------------------------
const openOf = ref<'view' | 'form' | 'remove' | null>(null)
const pressedId = ref<string | null>(null)
const pressed = computed(() => [...props.reminders, ...(done.data.value ?? [])].find((reminder) => reminder.id === pressedId.value) ?? null)
/** Stays while a dialog closes, also when it is not in the list any more. */
const last = shallowRef<AssetReminder | null>(null)
watch(pressed, (now) => now && (last.value = now))
let giveBack = async (): Promise<void> => {}
function press(reminder: AssetReminder | null): void {
  pressedId.value = reminder?.id ?? null
  last.value = reminder
  giveBack = reminder ? rowPlace('data-reminder-id', reminder.id, '[data-testid="add-reminder"]') : () => keepFocus('[data-testid="add-reminder"]')
  openOf.value = reminder ? 'view' : 'form'
}
watch(openOf, (what) => {
  if (!what) void giveBack()
})
const isOpen = (what: 'view' | 'form' | 'remove') => computed({ get: () => openOf.value === what, set: (now: boolean) => !now && openOf.value === what && (openOf.value = null) })
const viewOpen = isOpen('view')
const formOpen = isOpen('form')
const removeOpen = isOpen('remove')

async function onSaved(): Promise<void> {
  toasts.success(t(pressedId.value ? 'common.saved' : 'cost_centers.reminder.added'))
  await changed()
}
async function onDone(now: AssetReminder): Promise<void> {
  toasts.success(now.state === 'done' ? t('cost_centers.reminder.done.done') : t('cost_centers.reminder.done.next', { when: dueText(now) }))
  await changed()
  await giveBack()
}
async function onSnoozed(): Promise<void> {
  toasts.success(t('cost_centers.reminder.later.done'))
  await changed()
}

// --- it goes ------------------------------------------------------------------------------------------------------------------
const removing = useFormSubmit()
function ask(): void {
  removing.clear()
  openOf.value = 'remove'
}
async function remove(): Promise<void> {
  const id = pressedId.value
  if (!id) return
  const { ok } = await removing.run(async () => {
    try {
      await api.delete(`${path.value}/${id}`)
    } catch (cause) {
      if (isGone(cause)) return
      if (isBehind(cause) && stillHere()) {
        await changed()
        if (isAnswerLost(cause) && !pressed.value) return
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  openOf.value = null
  toasts.success(t('cost_centers.reminder.remove.done'))
  await changed()
  await giveBack()
}
</script>

<template>
  <UiCard :title="t('cost_centers.reminder.title')" data-testid="asset-reminders">
    <template v-if="mayAdd" #action>
      <UiButton variant="link" class="-my-1" data-testid="add-reminder" @click="press(null)">{{ t('cost_centers.reminder.add') }}</UiButton>
    </template>
    <UiList v-if="reminders.length">
      <AssetReminderRow v-for="reminder in reminders" :key="reminder.id" :reminder="reminder" @open="press(reminder)" />
    </UiList>
    <p v-else class="text-body text-muted" data-testid="no-reminders">{{ t(hasDistance ? 'cost_centers.reminder.empty_car' : 'cost_centers.reminder.empty') }}</p>

    <UiButton variant="link" class="mt-2" :aria-expanded="showsDone" data-testid="show-done" @click="toggleDone">{{ t(showsDone ? 'cost_centers.reminder.hide_done' : 'cost_centers.reminder.show_done') }}</UiButton>
    <UiAsync v-if="showsDone" :pending="done.pending.value && !done.data.value" :error="done.error.value" :empty="!done.data.value?.length" :empty-message="t('cost_centers.reminder.none_done')" :skeleton-count="1" @retry="done.reload()">
      <UiList data-testid="done-reminders">
        <AssetReminderRow v-for="reminder in done.data.value" :key="reminder.id" :reminder="reminder" @open="press(reminder)" />
      </UiList>
    </UiAsync>

    <AssetReminderDialog v-if="last" v-model:open="viewOpen" :reminder="pressed ?? last" :odometer="costCenter.odometer" :refresh="changed" @done="onDone" @snoozed="onSnoozed" @change="openOf = 'form'" @remove="ask" />
    <AssetReminderForm v-model:open="formOpen" :cost-center-id="costCenter.id" :reminder="pressedId ? (pressed ?? last) : null" :has-distance="hasDistance" :reload="changed" @saved="onSaved" @remove="ask" />
    <UiConfirmDialog v-model:open="removeOpen" :title="t('cost_centers.reminder.remove.title', { title: isolate(last?.title) })" :message="t('cost_centers.reminder.remove.text')" :confirm-label="t('common.delete')" danger :pending="removing.pending.value" :error="removing.error.value" @confirm="remove" />
  </UiCard>
</template>
