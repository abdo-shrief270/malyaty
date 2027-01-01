<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Share, SharedExpense } from '../../../../types/splits'

// One shared cost: what was paid, what comes back, and how each of the others stands. What a person may do comes from `can`.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const recorded = useRecorded()
const stillHere = useStillHere()
const { money } = useWorkText()

const id = String(route.params.id)
const path = `/shared-expenses/${encodeURIComponent(id)}`
const canView = computed(() => ['shared_expenses.view', 'transactions.view', 'dues.view'].every(can))
const split = useRecord<SharedExpense | null>(async () => (canView.value ? (await api.get<ApiData<SharedExpense>>(path)).data : null))
const shown = computed(() => split.data.value)
useHead({ title: () => shown.value?.title ?? t('splits.title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(again: () => Promise<void>): Promise<void> {
  await again()
  await giveFocusBack()
}

const figures = computed(() =>
  shown.value ? [['paid', shown.value.total], ['own', shown.value.own_part], ['back', shown.value.others_part]] as const : [],
)
const hasPaid = ({ due }: Share): boolean => !!due && due.settled.amount + due.waiting.amount > 0
/** `can.delete` is false for want of the right, or because something is paid of it: only the second needs a word. */
const isPaidOf = computed(() => !!shown.value && shown.value.can.update && !shown.value.can.delete && shown.value.shares.some(hasPaid))
const mayPay = computed(() => can('dues.update') && can('transactions.create'))
const canBePaid = ({ due }: Share): boolean => !!due && mayPay.value && due.status !== 'settled' && due.remaining.amount > due.waiting.amount

// --- taking it away -------------------------------------------------------------------------------------------------------
const askOpen = ref(false)
const ask = useFormSubmit()
const what = ref<'split' | 'both'>('split')
function question(): void {
  what.value = 'split'
  ask.clear()
  askOpen.value = true
}
watch(askOpen, (isOpen) => {
  if (!isOpen) void giveFocusBack()
})

async function remove(both: boolean): Promise<void> {
  try {
    await api.delete(both ? `${path}?cancel_transaction=true` : path)
  } catch (cause) {
    // Somebody else took it away: that is what was wanted, unless the expense was to go too.
    if (isGone(cause) && !both) return
    if (isBehind(cause) && stillHere()) {
      await split.refresh()
      if (isAnswerLost(cause) && isGone(split.error.value)) return
    }
    throw cause
  } finally {
    if (both) recorded.balancesChanged()
  }
}
async function confirm(): Promise<void> {
  const both = what.value === 'both'
  const transaction = shown.value!.transaction.id
  const { ok } = await ask.run(() => remove(both))
  if (!ok || !stillHere()) return
  askOpen.value = false
  toasts.success(t(both ? 'splits.remove.done_both' : 'splits.remove.done'))
  await navigateTo(localePath(both ? '/app/shared-expenses' : `/app/transactions/${transaction}`), { replace: true })
}

const rowClasses = 'flex flex-wrap items-baseline justify-between gap-x-4 py-3'
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView" :to="localePath('/app/shared-expenses')" :label="t('splits.title')" />
    <template v-if="!canView">
      <UiPageHeader :title="t('splits.title')" />
      <SettingsNoAccess />
    </template>
    <UiSkeleton v-else-if="split.pending.value" shape="card" />
    <ContactRecordError v-else-if="!shown" :error="split.error.value" :gone="t('splits.gone')" @retry="retry(split.load)" />
    <div v-else class="flex flex-col gap-[22px]" data-testid="split">
      <UiPageHeader :title="shown.title" class="mb-0!">
        <template v-if="shown.can.update || shown.can.delete" #actions>
          <UiButton v-if="shown.can.update" variant="secondary" size="sm" :to="localePath(`/app/shared-expenses/${id}/edit`)" data-testid="split-edit">{{ t('splits.edit') }}</UiButton>
          <UiButton v-if="shown.can.delete" variant="secondary" size="sm" data-testid="split-remove" @click="question">{{ t('splits.remove.action') }}</UiButton>
        </template>
      </UiPageHeader>
      <UiNotice v-if="split.stale.value" kind="attention" data-testid="stale">
        {{ t('contacts.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="retry(split.refresh)">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>
      <p v-if="isPaidOf" class="text-body text-muted" data-testid="why-not">{{ t('splits.remove.not') }}</p>

      <div class="grid items-start gap-[22px] lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <UiCard :title="t('splits.form.people')">
          <UiList>
            <UiListRow v-for="(share, at) in shown.shares" :key="at" class="[&>:last-child]:ms-auto [&>:nth-child(2)]:min-w-32" :data-share="share.contact?.id ?? 'me'">
              <template #start><UiAvatar :name="share.contact?.name ?? t('splits.you')" /></template>
              <template #title>
                <NuxtLink v-if="share.contact && can('contacts.view')" :to="localePath(`/app/contacts/${share.contact.id}`)" class="hover:text-primary"><bdi>{{ share.contact.name }}</bdi></NuxtLink>
                <bdi v-else>{{ share.contact?.name ?? t('splits.you') }}</bdi>
              </template>
              <template #caption>
                <template v-if="!share.due">{{ t('splits.own_part') }}</template>
                <UiStatus v-else-if="share.due.status === 'settled'" kind="positive">{{ t('splits.settled') }}</UiStatus>
                <span v-else class="flex flex-wrap gap-x-3">
                  <UiStatus v-if="share.due.is_overdue" kind="attention">{{ t('dues.late') }}</UiStatus>
                  <span>{{ share.due.settled.amount ? t('splits.left', { left: money(share.due.remaining), amount: money(share.amount) }) : t('splits.owes') }}</span>
                  <UiStatus v-if="share.due.waiting.amount" kind="attention">{{ t('dues.waiting_of', { amount: money(share.due.waiting) }) }}</UiStatus>
                </span>
              </template>
              <template #end>
                <UiMoney v-bind="share.amount" class="wrap-anywhere text-amount" />
                <UiButton v-if="canBePaid(share)" variant="secondary" size="sm" :to="localePath(`/app/dues/${share.due!.id}/pay`)" :aria-label="t('splits.pay_of', { name: isolate(share.contact!.name) })" data-testid="share-pay">{{ t('splits.pay') }}</UiButton>
              </template>
            </UiListRow>
          </UiList>
        </UiCard>
        <UiCard as="div">
          <dl class="flex flex-col divide-y divide-line text-body text-ink">
            <div v-for="[key, figure] in figures" :key="key" :class="rowClasses" class="first:pt-0" :data-figure="key">
              <dt class="text-muted">{{ t(`splits.${key}`) }}</dt>
              <dd class="text-row"><UiMoney v-bind="figure" class="wrap-anywhere" /></dd>
            </div>
            <div :class="rowClasses" data-figure="open">
              <dt class="text-row">{{ t('splits.still_owed') }}</dt>
              <dd class="text-stat"><UiMoney v-bind="shown.still_owed" class="wrap-anywhere" /></dd>
            </div>
            <div :class="rowClasses">
              <dt class="text-muted">{{ t('splits.form.from') }}</dt>
              <dd><NuxtLink :to="localePath(`/app/transactions/${shown.transaction.id}`)" class="inline-flex min-h-11 items-center font-semibold text-primary hover:text-primary-strong" data-testid="split-transaction"><bdi>{{ shown.transaction.account.name }}</bdi></NuxtLink></dd>
            </div>
            <div :class="rowClasses">
              <dt class="text-muted">{{ t('people.lend.day') }}</dt>
              <dd>{{ formatDate(shown.transaction.occurred_on, locale) }}</dd>
            </div>
            <div v-if="shown.category" :class="rowClasses" class="items-center!">
              <dt class="text-muted">{{ t('splits.form.category') }}</dt>
              <dd class="flex items-center gap-2"><CategoryIcon :icon="shown.category.icon" :color="shown.category.color" size="sm" />{{ shown.category.name }}</dd>
            </div>
            <div v-if="shown.due_on" :class="rowClasses">
              <dt class="text-muted">{{ t('people.lend.due') }}</dt>
              <dd>{{ formatDate(shown.due_on, locale) }}</dd>
            </div>
            <div v-if="shown.group_label" :class="rowClasses">
              <dt class="text-muted">{{ t('splits.group') }}</dt>
              <dd><bdi>{{ shown.group_label }}</bdi></dd>
            </div>
          </dl>
        </UiCard>
      </div>
    </div>

    <UiDialog v-model:open="askOpen" :title="t('splits.remove.title')" :description="t('splits.remove.text')" :locked="ask.pending.value">
      <fieldset v-if="shown?.can.cancel_transaction" class="flex flex-col gap-2">
        <legend class="mb-1.5 text-body font-semibold text-ink">{{ t('splits.remove.expense') }}</legend>
        <label v-for="choice in (['split', 'both'] as const)" :key="choice" class="flex min-h-11 cursor-pointer items-center gap-3 rounded-field border px-4 py-2 text-body text-ink has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary" :class="what === choice ? 'border-primary bg-primary-soft' : 'border-muted/70 bg-ground'">
          <input v-model="what" type="radio" name="what" :value="choice" class="size-5 shrink-0 accent-primary outline-none">
          {{ t(`splits.remove.${choice}`) }}
        </label>
      </fieldset>
      <UiNotice v-if="ask.error.value" kind="danger" data-testid="remove-error">{{ ask.error.value }}</UiNotice>
      <template #actions>
        <UiButton variant="secondary" size="sm" :disabled="ask.pending.value" data-testid="cancel" @click="askOpen = false">{{ t('transactions.void.back') }}</UiButton>
        <UiButton variant="danger" size="sm" :loading="ask.pending.value" data-testid="confirm" @click="confirm">{{ t('splits.remove.action') }}</UiButton>
      </template>
    </UiDialog>
  </div>
</template>
