<script setup lang="ts">
import type { TransactionType } from '../types/transactions'
import type { EntryDraft } from '../utils/entry-draft'
import type { EntryDraftForm } from '../composables/useEntryDraft'

// The fields a transaction and the template of one have in common. The amount and the account come first: with those an
// expense can be saved. What is needed less often waits under "More".
//
//   entry       useEntryDraft() of the same draft
//   types       the ones it can be; with one there is nothing to choose
//   problemOf   what is wrong with a field, by its name in the API
//   template    everything can stay open
//   isNew       nothing is recorded yet: the branch of the account is proposed
//   #after-accounts, #after-category, #more   what only a transaction has
const draft = defineModel<EntryDraft>('draft', { required: true })
const props = withDefaults(
  defineProps<{ entry: EntryDraftForm; types: readonly TransactionType[]; problemOf: (...names: string[]) => string | undefined; template?: boolean; isNew?: boolean; moreOpen?: boolean; focusAmount?: boolean }>(),
  { template: false, isNew: false, moreOpen: false, focusAmount: false },
)

const { t } = useI18n()
const { can, field } = useCapabilities()
const id = useId()

const isTransfer = computed(() => draft.value.type === 'transfer')
const kind = computed(() => kindOf(draft.value.type))
const showsContact = computed(() => can('contacts.view') || !!draft.value.contact)
const showsTags = computed(() => can('categories.view') || draft.value.tags.length > 0)

/** A template is used for one project after the other. */
const showsProject = computed(() => !props.template && !isTransfer.value && ((field('transaction.project') && can('projects.view')) || draft.value.lines.some((line) => line.project)))

/** A cost of a car: nothing that came in is one. */
const showsCostCenter = computed(() => !props.template && !isTransfer.value && ((kind.value === 'expense' && field('transaction.cost_center') && can('cost_centers.view')) || draft.value.lines.some((line) => line.costCenter)))
const showsDepartment = computed(() => !props.template && !isTransfer.value && ((field('transaction.department') && can('departments.view')) || draft.value.lines.some((line) => line.department)))
/** What is under "More" only for some: the words between the contact and the tags. */
const moreParts = computed(() => ([[showsProject, 'project'], [showsCostCenter, 'cost_center'], [showsDepartment, 'department']] as const).map(([isShown, name]) => (isShown.value ? t(`transactions.form.more_parts.${name}`) : '')).join(''))
const moreLabel = computed(() => (props.template ? t('transactions.form.more_template') : t('transactions.form.more', { parts: moreParts.value })))
/** It follows from the account, so it is in sight and not under "More". */
const showsBranch = computed(() => !props.template && ((field('transaction.branch') && can('branches.view')) || !!draft.value.branch))

const isOpen = ref(props.moreOpen || draft.value.lines.some((line) => line.project || line.costCenter || line.department) || !!draft.value.contact || draft.value.tags.length > 0)
watch(
  () => props.problemOf('contact_id', 'tag_ids', 'status', ...draft.value.lines.flatMap((_, at) => [`lines.${at}.project_id`, `lines.${at}.cost_center_id`, `lines.${at}.department_id`])),
  (problem) => problem && (isOpen.value = true),
)
const cost = computed(() => (props.entry.amounts.value ? unitCost(props.entry.amounts.value.out, props.entry.amounts.value.arrived) : null))
const lineProblem = (at: number, field: string): string | undefined => props.problemOf(`lines.${at}.${field}`, `lines.${at}.${field}.amount`)

const root = useTemplateRef<HTMLElement>('root')
onMounted(() => {
  if (!props.focusAmount) return
  const amount = root.value?.querySelector<HTMLInputElement>('[name="amount"]')
  amount?.focus({ preventScroll: true })
  // The one of a template: what is typed takes its place.
  amount?.select()
})
</script>

<template>
  <div ref="root" class="flex flex-col gap-5">
    <fieldset v-if="types.length > 1">
      <legend class="sr-only">{{ t('transactions.form.type') }}</legend>
      <div class="grid gap-2" :class="types.length === 3 ? 'grid-cols-3' : 'grid-cols-2'">
        <label
          v-for="type in types"
          :key="type"
          class="flex min-h-11 cursor-pointer flex-wrap items-center justify-center gap-x-2 rounded-field border px-2 py-2 text-center text-button has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary"
          :class="draft.type === type ? 'border-primary bg-primary-soft text-primary-strong' : 'border-muted/70 bg-ground text-ink hover:bg-surface'"
        >
          <input type="radio" :name="`${id}-type`" :value="type" :checked="draft.type === type" class="sr-only" :data-type="type" @change="entry.setType(type)">
          <UiIcon :name="transactionIcons[type]" :size="20" />
          {{ t(`transactions.types.${type}`) }}
        </label>
      </div>
      <p v-if="problemOf('type')" role="alert" class="mt-1.5 text-caption font-semibold text-danger">{{ problemOf('type') }}</p>
    </fieldset>

    <MoneyInput
      v-model="draft.amount"
      v-model:invalid="draft.amountInvalid"
      :currency="entry.currency.value"
      :label="t('transactions.form.amount')"
      name="amount"
      :required="!template"
      :hint="template ? t('transactions.templates.amount_hint') : undefined"
      :error="problemOf('amount', 'amount.amount', 'amount.currency')"
      class="[&_input]:text-stat [&_input]:font-bold"
    />
    <AccountPicker v-if="!isTransfer" :model-value="draft.account" :label="t('transactions.form.account')" :required="!template" :error="problemOf('account_id')" data-field="account" @update:model-value="entry.setAccount" />
    <template v-else>
      <AccountPicker :model-value="draft.account" :exclude="draft.to" :label="t('transactions.form.from')" :required="!template" :error="problemOf('from_account_id')" data-field="from" @update:model-value="entry.setAccount" />
      <AccountPicker :model-value="draft.to" :exclude="draft.account" :label="t('transactions.form.to')" :required="!template" :error="problemOf('to_account_id')" data-field="to" @update:model-value="entry.setTo" />
      <div v-if="entry.asksReceived.value">
        <MoneyInput v-model="draft.received" v-model:invalid="draft.receivedInvalid" :currency="entry.arrives.value ?? entry.base.value" :label="t('transactions.form.received')" name="received" :required="!template" :error="problemOf('received', 'received.amount', 'received.currency')" />
        <p v-if="cost" role="status" class="mt-1.5 text-body text-muted" data-testid="unit-cost"><ExchangeRateText v-bind="cost" /></p>
      </div>
    </template>
    <div v-if="entry.privacy.value">
      <p class="flex items-center gap-2 text-body font-semibold text-ink" data-testid="only-you"><UiIcon name="lock" :size="18" />{{ t(entry.privacy.value === 'all' ? 'transactions.only_you' : 'transactions.only_you_part') }}</p>
      <p v-if="entry.privacy.value === 'part'" class="text-caption text-muted" data-testid="others-see">{{ t('transactions.others_see') }}</p>
    </div>
    <UiNotice v-if="entry.asksAgain.value" data-testid="asks-again">{{ t('transactions.form.currency_changed') }}</UiNotice>
    <slot name="after-accounts" />
    <TransactionBranch v-if="showsBranch" v-model:draft="draft" :propose="isNew" :error="problemOf('branch_id')" />

    <TransactionSplit
      v-if="kind"
      v-model="draft.lines"
      :kind="kind"
      :total="draft.amount"
      :currency="entry.currency.value"
      :left="entry.isSplit.value ? entry.left.value : null"
      :error="problemOf('lines')"
      :error-of="lineProblem"
      :open="template"
    />
    <slot name="after-category" />
    <UiInput v-model="draft.description" :label="t('transactions.form.description')" :hint="t('transactions.form.description_hint')" name="description" autocomplete="off" :maxlength="500" :error="problemOf('description')" />

    <div v-if="showsContact || showsProject || showsCostCenter || showsDepartment || showsTags || $slots.more">
      <UiButton variant="link" :aria-expanded="isOpen" :aria-controls="`${id}-more`" data-testid="more-fields" @click="isOpen = !isOpen">
        {{ moreLabel }}
        <UiIcon name="chevron-down" :size="20" :class="{ 'rotate-180': isOpen }" />
      </UiButton>
      <div v-show="isOpen" :id="`${id}-more`" class="mt-3 flex flex-col gap-5" data-testid="more">
        <ContactPicker v-if="showsContact" v-model="draft.contact" :label="t('transactions.form.contact')" :flow="kind === 'income' ? 'in' : 'out'" :error="problemOf('contact_id')" />
        <TransactionProject v-if="showsProject" v-model="draft.lines" :error="problemOf(...draft.lines.map((_, at) => `lines.${at}.project_id`))" />
        <TransactionCostCenter v-if="showsCostCenter" v-model="draft.lines" :error="problemOf(...draft.lines.map((_, at) => `lines.${at}.cost_center_id`))" />
        <TransactionDepartment v-if="showsDepartment" v-model="draft.lines" :error="problemOf(...draft.lines.map((_, at) => `lines.${at}.department_id`))" />
        <TagPicker v-if="showsTags" v-model="draft.tags" :label="t('transactions.form.tags')" :error="problemOf('tag_ids')" />
        <slot name="more" />
      </div>
    </div>
  </div>
</template>
