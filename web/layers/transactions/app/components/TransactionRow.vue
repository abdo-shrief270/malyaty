<script setup lang="ts">
import type { Transaction } from '../types/transactions'

// One transaction in a list: what it was for, where it belongs, and the amount with the marks of docs/06: `+` for what
// came in. A transfer is there once per account, with where the money went or came from.
//
//   showDay     where no heading says the day (the dashboard)
//   selecting   the row is a checkbox instead of a link
//   problem     why the last change of several rows was refused for this one
const chosen = defineModel<boolean>('chosen', { default: false })
const props = withDefaults(defineProps<{ transaction: Transaction; showDay?: boolean; selecting?: boolean; problem?: string }>(), { showDay: false, selecting: false, problem: undefined })

const { t, locale } = useI18n()
const localePath = useLocalePath()
const { today } = useExchangeRates()
const id = useId()

const isTransfer = computed(() => props.transaction.type === 'transfer')
const isSplit = computed(() => props.transaction.lines.length > 1)
const category = computed(() => (isSplit.value ? null : (props.transaction.lines[0]?.category ?? null)))
const about = computed(() => {
  if (isTransfer.value) return null
  return isSplit.value ? t('transactions.split.into', { count: props.transaction.lines.length }) : (category.value?.name ?? t('transactions.no_category'))
})
/** Of a transfer: where the money went or came from. */
const moved = computed(() => {
  const { direction, counterpart } = props.transaction
  if (!isTransfer.value) return null
  const way = direction === 'out' ? 'to' : 'from'
  return counterpart?.account ? t(`transactions.row.${way}`, { name: isolate(counterpart.account.name) }) : t(`transactions.row.${way}_hidden`)
})
const title = computed(() => props.transaction.description || category.value?.name || moved.value || t(`transactions.types.${props.transaction.type}`))
const facts = computed(() => {
  const { transaction } = props
  return [
    ...(props.showDay ? [transaction.occurred_on === today.value ? t('transactions.today') : formatDate(transaction.occurred_on, locale.value)] : []),
    ...(about.value && about.value !== title.value ? [about.value] : []),
    isolate(transaction.account.name),
    ...(moved.value && moved.value !== title.value ? [moved.value] : []),
    ...(transaction.contact ? [isolate(transaction.contact.name)] : []),
  ]
})
const isRecorded = computed(() => props.transaction.status === 'posted')
</script>

<template>
  <!-- The title keeps some room beside a large amount, which goes under it when there is not enough. -->
  <UiListRow class="relative" :class="{ 'rounded-nav bg-primary-soft': selecting && chosen }" :data-transaction-id="transaction.id">
    <template #start>
      <span v-if="selecting" class="inline-flex size-11 items-center justify-center">
        <input :id="id" v-model="chosen" type="checkbox" class="size-5 accent-primary" :aria-describedby="`${id}-facts${problem ? ` ${id}-problem` : ''}`" data-testid="choose">
      </span>
      <CategoryIcon v-else-if="category" :icon="category.icon" :color="category.color" :muted="!isRecorded" />
      <span v-else class="inline-flex size-11 items-center justify-center rounded-full bg-ground text-muted" aria-hidden="true"><UiIcon :name="isSplit ? 'split' : transactionIcons[transaction.type]" :size="22" /></span>
    </template>
    <template #title>
      <label v-if="selecting" :for="id" class="cursor-pointer after:absolute after:inset-0"><bdi>{{ title }}</bdi></label>
      <!-- The whole row opens it. -->
      <NuxtLink v-else :to="localePath(`/app/transactions/${transaction.id}`)" class="after:absolute after:inset-0 after:rounded-nav focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ title }}</bdi></NuxtLink>
    </template>
    <template #caption>
      <span :id="`${id}-facts`"><span v-for="(fact, index) in facts" :key="index">{{ index ? ' · ' : '' }}{{ fact }}</span></span>
      <span v-if="!isRecorded || transaction.visibility === 'private'" class="flex flex-wrap items-center gap-x-3">
        <TransactionStatusText :transaction="transaction" />
        <AccountPrivateMark v-if="transaction.visibility === 'private'" />
      </span>
      <span v-if="problem" :id="`${id}-problem`" class="block font-semibold text-danger" data-testid="row-problem">{{ problem }}</span>
    </template>
    <template #end>
      <UiMoney v-bind="transaction.amount" :plus="transaction.status !== 'void' && transaction.direction === 'in'" class="wrap-anywhere text-amount" :class="{ 'text-muted!': !isRecorded, 'line-through': transaction.status === 'void' }" />
    </template>
  </UiListRow>
</template>
