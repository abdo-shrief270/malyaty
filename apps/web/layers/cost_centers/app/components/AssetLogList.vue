<script setup lang="ts">
import type { AssetLog, CostCenter } from '../types/cost-centers'

// Fuel and odometer, with what somebody may correct. What they may do with one is in its `can`.
//
//   refresh    asks for the list again after a change
//   detailed   says too whether the tank was full, and the note
const props = withDefaults(defineProps<{ costCenter: CostCenter; logs: AssetLog[]; refresh: () => Promise<void>; detailed?: boolean }>(), { detailed: false })

const { t } = useI18n()
const api = useWorkspaceApi()
const toasts = useToasts()
const accounts = useAccounts()
const stillHere = useStillHere()
const { money, logTitle, logCaption } = useAssetText()

// --- it is corrected --------------------------------------------------------------------------------------------------------
const formOpen = ref(false)
const formFor = ref<string | null>(null)
const edited = computed(() => props.logs.find((log) => log.id === formFor.value) ?? null)
let giveBack = async (): Promise<void> => {}
function press(log: AssetLog): void {
  formFor.value = log.id
  giveBack = rowPlace('data-log-id', log.id, '[data-testid="add-log"]')
  if (log.can.update) formOpen.value = true
  else ask()
}
watch(formOpen, (isOpen) => {
  if (!isOpen) void giveBack()
})
/** What it says now need not be on this list any more, such as one whose litres were taken out. */
const mayOpen = ({ can }: AssetLog): boolean => can.update || can.delete

// --- it goes ------------------------------------------------------------------------------------------------------------------
const askOpen = ref(false)
const asked = shallowRef<AssetLog | null>(null)
const alsoCancel = ref(false)
const removing = useFormSubmit()
function ask(): void {
  asked.value = edited.value
  formOpen.value = false
  alsoCancel.value = false
  removing.clear()
  askOpen.value = true
}
watch(askOpen, (isOpen) => {
  if (!isOpen) void giveBack()
})
const removeText = computed(() => {
  const { expense, can } = asked.value ?? {}
  return t(expense && !can?.cancel_transaction ? 'cost_centers.log.remove.text_expense' : 'cost_centers.log.remove.text')
})
async function remove(): Promise<void> {
  const log = asked.value
  if (!log) return
  const cancels = alsoCancel.value && log.can.cancel_transaction
  const { ok } = await removing.run(async () => {
    try {
      await api.delete(`/cost-centers/${props.costCenter.id}/logs/${log.id}`, cancels ? { query: { cancel_transaction: 'true' } } : undefined)
    } catch (cause) {
      if (isGone(cause)) return
      if (isBehind(cause) && stillHere()) {
        await props.refresh()
        if (isAnswerLost(cause) && !props.logs.some((item) => item.id === log.id)) return
      }
      throw cause
    }
  })
  // Also after a lost answer: the money may be back.
  if (cancels) void accounts.balancesChanged()
  if (!ok || !stillHere()) return
  askOpen.value = false
  toasts.success(t(cancels ? 'cost_centers.log.remove.done_expense' : 'cost_centers.log.remove.done'))
  await props.refresh()
  await giveBack()
}
</script>

<template>
  <div>
    <UiList>
      <UiListRow v-for="log in logs" :key="log.id" class="relative" :data-log-id="log.id">
        <template #start>
          <span class="inline-flex size-10 items-center justify-center rounded-full bg-ground text-primary-strong" aria-hidden="true"><UiIcon :name="log.fuel_liters ? 'fuel' : 'gauge'" :size="20" /></span>
        </template>
        <template #title>
          <button v-if="mayOpen(log)" type="button" class="text-start after:absolute after:inset-0 after:rounded-nav hover:text-primary focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary" data-testid="log-open" @click="press(log)">{{ logTitle(log) }}</button>
          <template v-else>{{ logTitle(log) }}</template>
        </template>
        <template #caption>
          {{ logCaption(log) }}
          <span v-if="log.expense && isPartOfExpense(log)" class="block" data-testid="log-part">{{ t('cost_centers.log.part_of', { total: money(log.expense.total) }) }}</span>
          <template v-if="detailed">
            <span v-if="log.is_full_tank"> · {{ t('cost_centers.log.was_full') }}</span>
            <span v-if="log.note" class="block"><bdi>{{ log.note }}</bdi></span>
          </template>
        </template>
        <template v-if="log.expense" #end>
          <UiStatus v-if="log.expense.status === 'pending'" kind="attention" data-testid="log-waiting">{{ t('cost_centers.log.waiting') }}</UiStatus>
          <UiMoney v-bind="log.expense.amount" class="text-amount text-ink" />
        </template>
      </UiListRow>
    </UiList>
    <AssetLogDialog v-model:open="formOpen" :cost-center="costCenter" :log="edited" :reload="refresh" @saved="refresh" @remove="ask" />
    <UiConfirmDialog v-model:open="askOpen" :title="t('cost_centers.log.remove.title')" :message="removeText" :confirm-label="t('common.delete')" danger :pending="removing.pending.value" :error="removing.error.value" @confirm="remove">
      <UiCheckbox v-if="asked?.can.cancel_transaction && asked.expense" v-model="alsoCancel" name="cancel_transaction" :label="t('cost_centers.log.remove.cancel', { amount: money(asked.expense.total) })" :hint="t(isPartOfExpense(asked) ? 'cost_centers.log.remove.cancel_hint_part' : 'cost_centers.log.remove.cancel_hint', { amount: money(asked.expense.amount) })" />
    </UiConfirmDialog>
  </div>
</template>
