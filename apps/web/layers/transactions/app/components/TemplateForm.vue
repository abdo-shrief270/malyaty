<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { TemplateInput, TransactionTemplate } from '../types/transactions'
import type { EntryDraft } from '../utils/entry-draft'

// Makes a template, or changes one (`template`). `start` has its fields, with the names of what it carries by id only.
// Everything but the name can stay open: it is asked when the template is used.
//
//   reload   gets the newest version into `template`: asked for when a change got no answer or was refused
const props = withDefaults(defineProps<{ template?: TransactionTemplate | null; start: EntryDraft; name?: string; reload?: () => Promise<void> }>(), { template: null, name: '', reload: undefined })
const emit = defineEmits<{ saved: [template: TransactionTemplate]; cancel: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const stillHere = useStillHere()
const form = useFormSubmit()
const accounts = useAccounts()
onMounted(() => void accounts.load())

const draft = reactive<EntryDraft>(copyDraft(props.start))
/** What the draft was filled with, to tell what is different. */
const begun = shallowRef(copyDraft(props.start))
const entry = useEntryDraft(draft, { open: true, known: () => currenciesOf(props.template?.payload) })
const factsOf = (template: TransactionTemplate | null) => ({ name: template?.name ?? props.name, is_shared: template?.is_shared ?? false, is_favorite: template?.is_favorite ?? false })
const facts = reactive(factsOf(props.template))
let filled = factsOf(props.template)
watch(
  () => props.template,
  (template) => {
    if (!template) return
    const now = factsOf(template)
    followRecord(facts, filled, now)
    filled = now
  },
)
// What the template records is one thing: a newer version replaces it while nothing of it was touched here.
watch(
  () => props.start,
  (now) => {
    if (sameDraft(draft, begun.value)) Object.assign(draft, copyDraft(now))
    begun.value = copyDraft(now)
  },
)

const saved = ref(false)
const isDirty = computed(() => !saved.value && (!sameDraft(draft, begun.value) || !sameDraft(facts, filled)))
const guard = useUnsavedGuard(() => isDirty.value)

const checked = ref(false)
const nameProblem = computed(() => (checked.value && !facts.name.trim() ? t('transactions.templates.name_missing') : undefined))
const sharesPrivate = computed(() => facts.is_shared && entry.privacy.value !== null)
const ofField: Record<string, EntryField> = { to_account_id: 'to', amount: 'amount', received: 'received', lines: 'lines' }
function problemOf(...names: string[]): string | undefined {
  const own = names.map((name) => ofField[name]).find((field) => field && entry.problems.value[field])
  if (own && checked.value) return entry.problems.value[own]
  return names.map((name) => form.fieldError(`payload.${name}`)).find(Boolean)
}
const shown = /^(name|is_shared|payload\.(type|account_id|from_account_id|to_account_id|amount(\..+)?|received(\..+)?|description|contact_id|tag_ids(\..+)?|lines(\.\d+\.(category_id|amount(\.amount)?|note))?))$/
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !shown.test(name))
  if (odd) return form.fieldError(odd)
  return names.length ? null : form.error.value
})

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[type="submit"]'))?.focus()
}

const input = (): TemplateInput => ({ name: facts.name.trim(), is_shared: facts.is_shared, is_favorite: facts.is_favorite, payload: entry.payload() })
function changesOf(template: TransactionTemplate): Partial<TemplateInput> {
  const { payload, ...now } = input()
  const { name, is_shared, is_favorite } = template
  return { ...changedFields(now, { name, is_shared, is_favorite }), ...(sameDraft(draft, begun.value) ? {} : { payload }) }
}

const unsure = ref<'new' | 'change' | null>(null)
async function send(): Promise<TransactionTemplate> {
  const { template } = props
  try {
    if (!template) return (await api.post<ApiData<TransactionTemplate>>('/templates', input())).data
    const changes = changesOf(template)
    if (!Object.keys(changes).length) return template
    return (await api.patch<ApiData<TransactionTemplate>>(`/templates/${template.id}`, changes)).data
  } catch (cause) {
    if (template && isBehind(cause) && stillHere()) {
      await props.reload?.()
      await nextTick()
      // It was saved after all.
      if (isAnswerLost(cause) && props.template && !Object.keys(changesOf(props.template)).length) return props.template
    }
    if (isAnswerLost(cause)) unsure.value = template ? 'change' : 'new'
    throw cause
  }
}

async function save(): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = true
  if (nameProblem.value || !entry.isReady.value || sharesPrivate.value) return toFirstError()
  unsure.value = null
  const { ok, value } = await form.run(send)
  if (!stillHere()) return
  if (!ok) return toFirstError()
  saved.value = true
  emit('saved', value)
}
const maySetShared = computed(() => !props.template || props.template.can.share)
</script>

<template>
  <form ref="element" class="flex max-w-xl flex-col gap-5" novalidate autocomplete="off" data-testid="template-form" @submit.prevent="save">
    <UiInput v-model="facts.name" :label="t('transactions.templates.name')" :hint="t('transactions.templates.name_hint')" name="name" required :maxlength="100" autocomplete="off" :error="nameProblem ?? form.fieldError('name')" />
    <TransactionFields v-model:draft="draft" :entry="entry" :types="transactionTypes" :problem-of="problemOf" template />
    <div>
      <fieldset v-if="maySetShared" :aria-describedby="sharesPrivate || form.fieldError('is_shared') ? 'shared-problem' : undefined">
        <legend class="mb-1.5 text-body font-semibold text-ink">{{ t('transactions.templates.who') }}</legend>
        <div class="flex flex-wrap gap-2">
          <CategoryFilterChip v-for="value in [false, true]" :key="String(value)" :label="t(value ? 'transactions.templates.shared' : 'transactions.templates.own')" :pressed="facts.is_shared === value" class="border border-muted/70" :data-shared="value" @click="facts.is_shared = value" />
        </div>
        <p v-if="sharesPrivate || form.fieldError('is_shared')" id="shared-problem" role="alert" class="mt-1.5 text-caption font-semibold text-danger" data-testid="shared-problem">{{ sharesPrivate ? t('transactions.templates.shared_private') : form.fieldError('is_shared') }}</p>
      </fieldset>
      <UiCheckbox v-model="facts.is_favorite" :label="t('transactions.templates.favourite')" :hint="t(facts.is_shared ? 'transactions.templates.favourite_hint_shared' : 'transactions.templates.favourite_hint')" name="is_favorite" class="mt-3" />
    </div>

    <UiNotice v-if="unsure" kind="attention" data-testid="template-unsure">
      {{ t(`transactions.templates.unsure_${unsure}`) }}
      <template v-if="unsure === 'new'" #action><a :href="localePath('/app/transactions/templates')" target="_blank" class="inline-flex min-h-11 items-center rounded-nav px-1 text-button text-primary underline-offset-4 hover:underline">{{ t('transactions.unsure.look') }}</a></template>
    </UiNotice>
    <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    <div class="flex flex-wrap gap-3">
      <UiButton type="submit" :loading="form.pending.value" data-testid="template-save">{{ t('common.save') }}</UiButton>
      <UiButton variant="secondary" :disabled="form.pending.value" @click="$emit('cancel')">{{ t('common.cancel') }}</UiButton>
    </div>
    <UnsavedQuestion :guard="guard" />
  </form>
</template>
