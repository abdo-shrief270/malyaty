<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { Transaction } from '../types/transactions'

// What keeps a transaction as it is (`in_use_by`), in the words of the API, and the way to a loan or a shared expense: which
// one that is, is asked when somebody wants to go there.
const props = defineProps<{ transaction: Transaction }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const stillHere = useStillHere()
const looking = useFormSubmit()
const isMissing = ref(false)

const holder = computed(() => {
  const of = props.transaction.in_use_by?.module
  if (of === 'people_ledger' && can('people_ledger.view') && can('dues.view') && props.transaction.contact) return 'loan'
  return of === 'shared_expenses' && can('shared_expenses.view') && can('dues.view') ? 'split' : null
})

async function splitOf(id: string): Promise<string | null> {
  const { data } = await api.get<ApiPage<{ id: string }>>('/shared-expenses', { query: { filter: { transaction_id: id }, limit: 1 } })
  return data[0] ? `/app/shared-expenses/${data[0].id}` : null
}

/** The transaction does not say which loan it is of, only with whom: it is looked for among theirs. */
async function loanOf(id: string, contact: string): Promise<string | null> {
  let cursor: string | null = null
  do {
    const page: ApiPage<{ id: string; transaction: { transaction_id: string | null } | null }> = await api.get('/loans', { query: { filter: { contact_id: contact }, limit: 100, cursor } })
    const found = page.data.find((loan) => loan.transaction?.transaction_id === id)
    if (found) return `/app/people/loans/${found.id}`
    cursor = page.meta.next_cursor
  } while (cursor && stillHere())
  return null
}

async function open(): Promise<void> {
  const { id, contact } = props.transaction
  isMissing.value = false
  const { ok, value } = await looking.run(() => (holder.value === 'loan' ? loanOf(id, contact!.id) : splitOf(id)))
  if (!ok || !stillHere()) return
  if (value) await navigateTo(localePath(value))
  else isMissing.value = true
}
</script>

<template>
  <UiNotice v-if="transaction.in_use_by" data-testid="in-use">
    {{ transaction.in_use_by.message }}
    <span v-if="looking.error.value || isMissing" role="alert" class="block font-semibold text-danger" data-testid="holder-error">{{ looking.error.value ?? t('transactions.holder.missing') }}</span>
    <template v-if="holder" #action>
      <UiButton variant="secondary" size="sm" :loading="looking.pending.value" data-testid="open-holder" @click="open">{{ t(`transactions.holder.${holder}`) }}</UiButton>
    </template>
  </UiNotice>
</template>
