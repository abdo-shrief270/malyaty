<script setup lang="ts">
import type { BudgetGroupKey } from '../../../types/budgets'

// How this workspace plans its spending, and the plan itself. Choosing a way takes `budgets.manage`; who may only change envelopes
// sees those, while they are the way.
const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const toasts = useToasts()
const stillHere = useStillHere()
const { money } = useBudgetText()
const { list } = useLabels()
useHead({ title: () => t('budgets.setup.title') })

const setup = useBudgetSetup()
const { plan, mode, way, income, pot, lastMonth, limits, limitsOut, envelopes, envelopesOut, targets, percents, percentSum, wantedTargets, switches, envelopeSwitch, toShare } = setup
const currency = computed(() => income.value.currency)
const canChoose = computed(() => can('budgets.manage'))
const canOpen = computed(() => canChoose.value || can('budgets.update'))
/** Only the envelopes are for who may not choose the way. */
const isElsewhere = computed(() => !canChoose.value && mode.value !== 'envelope')

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(): Promise<void> {
  await plan.load()
  await giveFocusBack()
}

const form = useFormSubmit()
const checked = ref(false)
watch(way, () => {
  checked.value = false
  form.clear()
})

// --- what is wrong with it ------------------------------------------------------------------------------------------------
const groups: BudgetGroupKey[] = ['needs', 'wants', 'savings']
const refused = computed<Record<string, string>>(() => {
  const found: Record<string, string> = {}
  for (const [name, [message]] of Object.entries(form.fieldErrors.value)) {
    const at = /^(?:limits|envelopes)\.(\d+)\./.exec(name)
    const id = at && setup.sent.value[Number(at[1])]
    if (id && message) found[id] ??= message
  }
  return found
})
function problemOf(row: PlanRow): string | null {
  if (row.invalid) return t('currency.money.number')
  if (row.amount === null) return row.saved === null ? null : t(way.value === 'envelope' ? 'budgets.setup.missing_or_zero' : 'budgets.setup.missing_or_out')
  if (row.amount < 0 || (row.amount === 0 && way.value === 'category_limit')) return t('transactions.form.missing.zero')
  return row.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null
}
const rows = computed(() => (way.value === 'envelope' ? envelopes.value : limits.value))
const problems = computed(() => Object.fromEntries(rows.value.flatMap((row) => (problemOf(row) ? [[row.category.id, problemOf(row)]] : []))))
const errors = computed(() => ({ ...refused.value, ...(checked.value ? problems.value : {}) }))
/** Nothing at all was typed. */
const isEmpty = computed(() => way.value !== 'percentage' && !rows.value.some((row) => row.amount !== null) && !(way.value === 'category_limit' ? limitsOut : envelopesOut).value.length)
const otherError = computed(() => {
  if (checked.value && isEmpty.value) return t('budgets.setup.nothing')
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !/^(?:limits|envelopes)\.\d+\./.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})
const sumText = computed(() => {
  if (percents.value.includes(null)) return { ok: false, text: t('budgets.setup.whole') }
  const sum = percentSum.value
  if (sum === 100) return { ok: true, text: t('budgets.setup.sum_ok') }
  return { ok: false, text: t(sum < 100 ? 'budgets.setup.sum_less' : 'budgets.setup.sum_more', { sum, part: Math.abs(100 - sum) }) }
})

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[data-testid="add-category"], input'))?.focus()
}

// --- it is saved ------------------------------------------------------------------------------------------------------------
const isDirty = computed(() => plan.data.value !== null && setup.isDirty.value)
const guard = useUnsavedGuard(() => isDirty.value && !isSaved.value)
const isSaved = ref(false)
const askOpen = ref(false)
watch(askOpen, (isOpen) => {
  if (!isOpen) void keepFocus('[data-testid="save-plan"]')
})

async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  if (way.value === 'percentage' ? !wantedTargets.value : isEmpty.value || Object.keys(problems.value).length > 0) return toFirstError()
  // What is planned now is put away: that is asked first.
  if (mode.value !== 'none' && mode.value !== way.value) askOpen.value = true
  else await send()
}
async function send(): Promise<void> {
  askOpen.value = false
  const { ok, value: back } = await form.run(setup.save)
  if (!stillHere()) return
  if (!ok) return toFirstError()
  isSaved.value = true
  toasts.success(back.length ? t('budgets.setup.saved_back', { names: list(back.map((name) => isolate(name))) }) : t('budgets.setup.saved'))
  await navigateTo(localePath('/app/budgets'))
}
/** What there is to share out, and where it is from. */
const potText = computed(() => {
  const received = t('budgets.setup.received', { amount: money(income.value) })
  const before = sumUnits(pot.value, -income.value.amount)
  return before ? `${received}. ${t(before > 0 ? 'budgets.envelopes.from_before' : 'budgets.envelopes.from_before_less', { amount: money({ amount: Math.abs(before), currency: currency.value }) })}` : received
})
const limitWords = computed(() => ({ label: (name: string) => t('budgets.setup.limit_for', { name }), out: t('budgets.setup.limits_out') }))
const envelopeWords = computed(() => ({ label: (name: string) => t('budgets.setup.envelope_for', { name }), out: t('budgets.setup.envelopes_out') }))
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="can('budgets.view')" :to="localePath('/app/budgets')" :label="t('budgets.title')" />
    <UiPageHeader :title="t(canChoose ? 'budgets.setup.title' : 'budgets.setup.title_envelopes')" />
    <SettingsNoAccess v-if="!canOpen || !can('budgets.view')" />
    <UiSkeleton v-else-if="plan.pending.value" shape="card" />
    <UiErrorState v-else-if="plan.error.value" :error="plan.error.value" @retry="retry" />
    <UiNotice v-else-if="isElsewhere" data-testid="setup-elsewhere">{{ t('budgets.setup.elsewhere') }}</UiNotice>
    <form v-else ref="element" class="flex flex-col gap-[22px]" novalidate autocomplete="off" data-testid="setup" @submit.prevent="save">
      <BudgetWayChoice v-if="canChoose" v-model="way" :disabled="form.pending.value" />
      <div class="grid items-start gap-[22px] lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <UiCard v-if="way === 'category_limit'" :title="t('budgets.setup.limits')">
          <BudgetPlanRows v-model:rows="limits" v-model:out="limitsOut" :currency="currency" :last-month="lastMonth" :errors="errors" :words="limitWords" />
        </UiCard>
        <UiCard v-else-if="way === 'envelope'" :title="t('budgets.setup.envelopes')" :description="t('budgets.setup.envelopes_text')">
          <BudgetPlanRows v-model:rows="envelopes" v-model:out="envelopesOut" :currency="currency" :last-month="lastMonth" :errors="errors" :words="envelopeWords" />
        </UiCard>
        <UiCard v-else :title="t('budgets.setup.targets')" :description="t('budgets.setup.targets_text')">
          <div class="flex flex-col gap-4">
            <UiInput
              v-for="(group, index) in groups"
              :key="group"
              v-model="targets[group]"
              :name="group"
              inputmode="numeric"
              :label="t('budgets.setup.percent_of', { name: t(`budgets.groups.${group}`) })"
              :hint="percents[index] === null || !income.amount ? undefined : t('budgets.setup.worth', { amount: money({ amount: percentPart(income.amount, percents[index]!), currency }) })"
              :maxlength="6"
              required
              :error="checked && percents[index] === null ? t('budgets.setup.whole') : form.fieldError(`targets.${group}`)"
              :data-testid="`target-${group}`"
            />
            <p role="status" class="text-body font-semibold" :class="sumText.ok ? 'text-positive' : 'text-attention'" data-testid="percent-sum">{{ sumText.text }}</p>
          </div>
        </UiCard>

        <div class="flex flex-col gap-[22px]">
          <UiCard v-if="way === 'category_limit'" :title="t('budgets.alerts.title')"><BudgetAlerts v-model:near="switches.near" v-model:used="switches.used" v-model:carry="switches.carry" /></UiCard>
          <UiCard v-else-if="way === 'envelope'" :title="t(toShare < 0 ? 'budgets.envelopes.too_much' : 'budgets.envelopes.to_share')">
            <div role="status" data-testid="to-share">
              <p class="text-stat-lg" :class="toShare < 0 ? 'text-attention' : 'text-ink'"><UiMoney :amount="Math.abs(toShare)" :currency="currency" class="max-w-full flex-wrap" /></p>
              <p class="text-caption text-muted">{{ potText }}</p>
            </div>
            <div class="mt-3 border-t border-line pt-3">
              <UiSwitch :model-value="envelopeSwitch ?? false" :label="t('budgets.setup.stays')" data-testid="envelope-stays" @update:model-value="envelopeSwitch = $event" />
              <p v-if="envelopeSwitch === null" class="text-caption text-muted">{{ t('budgets.alerts.mixed') }}</p>
            </div>
          </UiCard>
          <UiNotice v-if="setup.isHalf.value && otherError !== null" kind="attention" :title="t('budgets.setup.half')" data-testid="setup-half">{{ otherError }}</UiNotice>
          <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
          <UiNotice v-else-if="checked && Object.keys(errors).length" kind="danger" data-testid="form-error">{{ t('budgets.setup.check') }}</UiNotice>
          <div><UiButton type="submit" :loading="form.pending.value" class="max-sm:w-full" data-testid="save-plan">{{ t('budgets.setup.save') }}</UiButton></div>
        </div>
      </div>
    </form>
    <UiConfirmDialog v-model:open="askOpen" :title="t('budgets.setup.change_title')" :message="t('budgets.setup.change_text', { way: t(`budgets.ways.${way}.title`) })" :confirm-label="t('budgets.setup.change')" @confirm="send" />
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
