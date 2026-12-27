<script setup lang="ts">
import type { CategoryKind, TagSummary } from '#layers/categories/app/types/categories'
import type { ContactSummary } from '#layers/contacts/app/types/contacts'
import type { BulkAction, BulkInput, Transaction } from '../types/transactions'

// One thing done to all the chosen transactions, or to none of them. The bar stays at the bottom while rows are chosen.
//
//   done      with what was done
//   refused   nothing changed: why, by id, for the rows
//   unsure    no answer came, so the list has to be asked for again
const props = defineProps<{ chosen: Transaction[]; allChosen: boolean }>()
const emit = defineEmits<{ done: [action: BulkAction, ids: string[]]; refused: [reasons: Record<string, string>]; unsure: []; all: []; close: [] }>()

const { t } = useI18n()
const { can } = useCapabilities()
const describe = useApiErrorMessage()
const recorded = useRecorded()
const stillHere = useStillHere()
const form = useFormSubmit()
const sender = useOncePost({ statusSaysIt: true })

type Question = 'category' | 'contact' | 'tags' | 'post' | 'void' | 'delete'
const may = (name: keyof Transaction['can']): boolean => props.chosen.some((transaction) => transaction.can[name])
const questions = computed<Question[]>(() => [
  ...(may('update') && can('categories.view') ? (['category', 'tags'] as const) : []),
  ...(may('update') && can('contacts.view') ? (['contact'] as const) : []),
  ...(may('post') ? (['post'] as const) : []),
  ...(may('void') ? (['void'] as const) : []),
  ...(may('delete') ? (['delete'] as const) : []),
])

const asking = ref<Question>('category')
const isOpen = ref(false)
const category = ref<string | null>(null)
const contact = ref<ContactSummary | null>(null)
const tags = ref<TagSummary[]>([])
const takesOff = ref(false)
const reason = ref('')
const checked = ref(false)

function ask(question: Question): void {
  asking.value = question
  category.value = contact.value = null
  tags.value = []
  takesOff.value = checked.value = false
  reason.value = ''
  form.clear()
  isOpen.value = true
}

/** Categories are for money spent or for money received, not for both. */
const kinds = computed(() => [...new Set(props.chosen.map((transaction) => kindOf(transaction.type)).filter((kind): kind is CategoryKind => kind !== null))])
const tooMany = computed(() => props.chosen.length > MAX_BULK)
const missing = computed(() => {
  if (asking.value === 'tags' && !tags.value.length) return t('transactions.bulk.tags_missing')
  if (asking.value === 'void' && !reason.value.trim()) return t('transactions.void.reason_missing')
  return undefined
})

function input(): BulkInput {
  const ids = props.chosen.map((transaction) => transaction.id)
  switch (asking.value) {
    case 'category':
      return { ids, action: 'set_category', category_id: category.value }
    case 'contact':
      return { ids, action: 'set_contact', contact_id: contact.value?.id ?? null }
    case 'tags':
      return { ids, action: takesOff.value ? 'remove_tags' : 'add_tags', tag_ids: tags.value.map((tag) => tag.id) }
    case 'void':
      return { ids, action: 'void', reason: reason.value.trim() }
    default:
      return { ids, action: asking.value }
  }
}

async function confirm(): Promise<void> {
  checked.value = true
  if (missing.value) return
  const body = input()
  let failure: unknown = null
  const { ok } = await form.run(() =>
    sender.post('/transactions/bulk', body).catch((cause: unknown) => {
      failure = cause
      throw cause
    }),
  )
  const isLost = !ok && isAnswerLost(failure)
  if ((ok || isLost) && ['post', 'void'].includes(body.action)) recorded.balancesChanged()
  if (!stillHere()) return
  if (ok) {
    isOpen.value = false
    emit('done', body.action, body.ids)
  } else if (isApiError(failure) && failure.is('bulk_refused')) {
    isOpen.value = false
    const errors = (failure.details.errors ?? {}) as Record<string, { code: string; message: string }>
    emit('refused', Object.fromEntries(Object.entries(errors).map(([id, { code, message }]) => [id, describe(new ApiError(422, code, message))])))
  } else if (isLost) {
    isOpen.value = false
    emit('unsure')
  }
}
</script>

<template>
  <div class="sticky bottom-0 z-20 -mx-1 border-t border-line bg-ground px-1 py-3" role="group" :aria-label="t('transactions.bulk.label')" data-testid="bulk">
    <div class="flex flex-wrap items-center gap-2">
      <p role="status" class="me-auto text-body font-semibold text-ink" data-testid="bulk-count">{{ t('transactions.bulk.count', { count: chosen.length }) }}</p>
      <UiButton v-if="!allChosen" variant="link" data-testid="bulk-all" @click="$emit('all')">{{ t('transactions.bulk.all') }}</UiButton>
      <UiButton variant="link" data-testid="bulk-close" @click="$emit('close')">{{ t('transactions.bulk.close') }}</UiButton>
    </div>
    <p v-if="tooMany" role="alert" class="text-caption font-semibold text-danger" data-testid="bulk-too-many">{{ t('transactions.bulk.too_many', { max: MAX_BULK }) }}</p>
    <div v-else-if="questions.length" class="mt-1 flex gap-2 overflow-x-auto pb-1">
      <UiButton v-for="question in questions" :key="question" variant="secondary" size="sm" class="shrink-0" :data-bulk="question" @click="ask(question)">{{ t(`transactions.bulk.actions.${question}`) }}</UiButton>
    </div>
    <p v-else-if="chosen.length" class="text-caption text-muted" data-testid="bulk-nothing">{{ t('transactions.bulk.nothing') }}</p>

    <TransactionReasonDialog
      v-if="asking === 'void'"
      v-model:open="isOpen"
      v-model:reason="reason"
      :title="t('transactions.bulk.void.title', { count: chosen.length })"
      :message="t('transactions.void.text')"
      :confirm-label="t('transactions.bulk.actions.void')"
      :pending="form.pending.value"
      :error="form.fieldError('reason') ? null : form.error.value"
      :reason-error="(checked ? missing : undefined) ?? form.fieldError('reason')"
      @confirm="confirm"
    />
    <UiConfirmDialog
      v-else
      v-model:open="isOpen"
      :title="t(`transactions.bulk.${asking}.title`, { count: chosen.length })"
      :message="t(`transactions.bulk.${asking}.text`)"
      :confirm-label="t(asking === 'post' || asking === 'delete' ? `transactions.bulk.actions.${asking}` : 'common.save')"
      :danger="asking === 'delete'"
      :pending="form.pending.value"
      :error="form.error.value"
      :confirm-disabled="asking === 'category' && kinds.length !== 1"
      @confirm="confirm"
    >
      <template v-if="asking === 'category'">
        <CategoryPicker v-if="kinds.length === 1" v-model="category" :kind="kinds[0]!" :label="t('transactions.form.category')" :hint="t('transactions.bulk.category.empty')" />
        <UiNotice v-else data-testid="bulk-kinds">{{ t(kinds.length ? 'transactions.bulk.category.mixed' : 'transactions.bulk.category.none') }}</UiNotice>
      </template>
      <ContactPicker v-else-if="asking === 'contact'" v-model="contact" :label="t('transactions.form.contact')" :hint="t('transactions.bulk.contact.empty')" />
      <template v-else-if="asking === 'tags'">
        <div class="flex flex-wrap gap-2" role="group" :aria-label="t('transactions.bulk.tags.what')">
          <CategoryFilterChip :label="t('transactions.bulk.tags.add')" :pressed="!takesOff" data-testid="tags-add" @click="takesOff = false" />
          <CategoryFilterChip :label="t('transactions.bulk.tags.remove')" :pressed="takesOff" data-testid="tags-remove" @click="takesOff = true" />
        </div>
        <TagPicker v-model="tags" :create="!takesOff" :stay-open="false" :label="t('transactions.form.tags')" :error="checked ? missing : undefined" />
      </template>
    </UiConfirmDialog>
  </div>
</template>
