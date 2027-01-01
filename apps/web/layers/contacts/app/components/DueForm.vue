<script setup lang="ts">
import type { AttachmentUploads } from '#layers/attachments/app/composables/useAttachmentUploads'
import type { ApiData } from '~/types/api'
import type { ContactSummary, Due, DueDirection, DueInput } from '../types/contacts'

// Notes an amount somebody owes, or changes one (`due`). A change sends only what is different; once something is paid
// or waits to be, the contact, the direction and the currency are fixed and the amount cannot go below that.
//
//   contact, direction   what a new one starts with
//   uploads              files for a new one; the page sends them after `saved`
//   recorded             a loan that moved money in an account, which keeps what its transaction says
//   reload               gets the newest version into `due`: asked for when a change got no answer or was refused
const props = withDefaults(defineProps<{ due?: Due | null; contact?: ContactSummary | null; direction?: DueDirection | null; uploads?: AttachmentUploads; recorded?: boolean; reload?: () => Promise<void> }>(), {
  due: null,
  contact: null,
  direction: null,
  uploads: undefined,
  recorded: false,
  reload: undefined,
})
const emit = defineEmits<{ saved: [due: Due]; cancel: [] }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { capabilities } = useCapabilities()
const { current } = useWorkspaces()
const stillHere = useStillHere()
const form = useFormSubmit()
const id = useId()

const base = computed(() => current.value?.base_currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')

const fieldsOf = (due: Due | null) => ({
  direction: due?.direction ?? props.direction ?? ('' as const),
  contact: due ? { id: due.contact.id, name: due.contact.name } : props.contact,
  title: due?.title ?? '',
  amount: due ? due.amount.amount : null,
  currency: (due?.amount.currency ?? base.value) as string | null,
  due_on: due?.due_on ?? '',
  notes: due?.notes ?? '',
})
type Fields = ReturnType<typeof fieldsOf>
const draft = reactive<Fields>(fieldsOf(props.due))
let filled: Fields = fieldsOf(props.due)
const amountInvalid = ref(false)
const checked = ref(false)
const saved = ref(false)

/** Paid of it, or waiting to be. */
const taken = computed(() => (props.due ? takenOf(props.due) : null))
/** What a payment or the transaction of a loan was about stays. */
const isFixed = computed(() => props.recorded || !!taken.value?.amount)

watch(
  () => props.due,
  (due) => {
    if (!due) return
    const now = fieldsOf(due)
    followRecord(draft, filled, now)
    if (isFixed.value) Object.assign(draft, { direction: now.direction, contact: now.contact, currency: now.currency })
    filled = now
  },
)

const dirty = computed(() => !saved.value && (amountInvalid.value || Object.keys(changedFields({ ...draft }, filled)).length > 0 || !!props.uploads?.drafts.value.length))
const guard = useUnsavedGuard(() => dirty.value)

// --- what is missing --------------------------------------------------------------------------------------------------
const missing = computed(() => ({
  direction: draft.direction ? null : t('dues.form.missing.direction'),
  contact: draft.contact ? null : t('dues.form.missing.contact'),
  title: draft.title.trim() ? null : t('dues.form.missing.title'),
  amount: amountProblem.value,
  currency: draft.currency ? null : t('dues.form.missing.currency'),
}))
const amountProblem = computed(() => {
  if (draft.amount === null) return t('dues.form.missing.amount')
  if (draft.amount <= 0) return t('dues.form.missing.zero')
  if (taken.value && draft.amount < taken.value.amount) return t(props.due!.waiting.amount ? 'dues.form.below_taken' : 'dues.form.below_paid', { paid: isolate(formatMoney(taken.value.amount, taken.value.currency, locale.value)) })
  return null
})
/** A day of which only a part is typed: the browser hands it over as no day at all. */
const dayIncomplete = ref(false)
watch(() => draft.due_on, () => (dayIncomplete.value = false))
const problem = (field: keyof typeof missing.value, ...names: string[]): string | undefined =>
  (checked.value ? missing.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const shownFields = ['contact_id', 'direction', 'title', 'amount', 'amount.amount', 'amount.currency', 'due_on', 'notes']
const fieldFailed = computed(() => shownFields.some((name) => form.fieldError(name)))

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"], [data-invalid] input')
  // The button was off while it was sent, and lost the focus.
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[type="submit"]'))?.focus()
}

// --- saving -----------------------------------------------------------------------------------------------------------
const once = createOnceKey()
/**
 * It may be saved. A new one can be sent again as it is after a lost answer (`new`) and while the first attempt is on
 * its way (`running`). `stuck`: the API keeps its answer to a key, also one that says it failed, so only a new key gets
 * another; and a new key can record it twice.
 */
const unsure = ref<'new' | 'running' | 'stuck' | 'change' | null>(null)
/** The API lets a request run for a minute (apps/api/docker/php.prod.ini). One that crashed holds its key for longer. */
const LONGEST_REQUEST = 2 * 60_000
let running: { key: string; since: number } | null = null

function doubt(cause: unknown, key: string): typeof unsure.value {
  if (isApiError(cause) && cause.is('idempotency_in_progress')) {
    if (running?.key !== key) running = { key, since: Date.now() }
    return Date.now() - running.since > LONGEST_REQUEST ? 'stuck' : 'running'
  }
  if (!isAnswerLost(cause)) return null
  // 502 and 504 are of a proxy that got no answer: the request may still be running, and its key says so.
  return isApiError(cause) && cause.status >= 500 && ![502, 504].includes(cause.status) ? 'stuck' : 'new'
}

const input = (fields: Fields): DueInput => ({
  contact_id: fields.contact?.id ?? '',
  direction: fields.direction as DueDirection,
  title: fields.title.trim(),
  amount: { amount: fields.amount ?? 0, currency: fields.currency ?? '' },
  due_on: fields.due_on || null,
  notes: fields.notes.trim() || null,
})
const changes = (due: Due): Partial<DueInput> => changedFields(input({ ...draft }), input(fieldsOf(due)))

async function create(): Promise<Due> {
  const body = input({ ...draft })
  const key = once.keyFor(body)
  try {
    return (await api.post<ApiData<Due>>('/dues', body, { headers: { 'Idempotency-Key': key } })).data
  } catch (cause) {
    unsure.value = doubt(cause, key)
    throw cause
  }
}

async function change(due: Due): Promise<Due> {
  const changed = changes(due)
  if (!Object.keys(changed).length) return due
  try {
    return (await api.patch<ApiData<Due>>(`/dues/${due.id}`, changed)).data
  } catch (cause) {
    if (isBehind(cause) && stillHere()) {
      await props.reload?.()
      await nextTick()
      // It was saved after all.
      if (isAnswerLost(cause) && props.due && !Object.keys(changes(props.due)).length) return props.due
    }
    if (isAnswerLost(cause)) unsure.value = 'change'
    throw cause
  }
}

async function save(): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = true
  dayIncomplete.value = element.value?.querySelector<HTMLInputElement>('[name="due_on"]')?.validity?.badInput ?? false
  if (dayIncomplete.value || amountInvalid.value || Object.values(missing.value).some(Boolean)) return toFirstError()
  const before = props.due ? null : unsure.value
  unsure.value = null
  const { ok, value } = await form.run(() => (props.due ? change(props.due) : create()))
  if (!stillHere()) return
  // What was sent first may still be recorded, whatever was said to the corrected one.
  if (!ok) unsure.value ??= before
  if (!ok) return toFirstError()
  saved.value = true
  emit('saved', value)
}

/** Somebody looked, and it is not in the list: record it as something new. */
function saveAsNew(): void {
  once.renew()
  void save()
}

// Everybody who may see what is owed sees it; there is nobody to say that to who is alone in their own workspace.
const isAlone = computed(() => capabilities.value?.workspace.type === 'personal' && capabilities.value.limits.members?.used === 1)
</script>

<template>
  <form ref="element" class="flex max-w-xl flex-col gap-5" novalidate autocomplete="off" data-testid="due-form" @submit.prevent="save">
    <p v-if="!isAlone" class="text-body text-muted" data-testid="due-shared">{{ t('dues.form.shared') }}</p>
    <UiNotice v-if="isFixed" data-testid="due-fixed">{{ t(recorded ? 'dues.form.recorded_loan' : 'dues.form.fixed') }}</UiNotice>

    <fieldset :disabled="isFixed" :data-invalid="problem('direction', 'direction') ? '' : undefined" :aria-describedby="problem('direction', 'direction') ? `${id}-direction` : undefined">
      <legend class="mb-1.5 text-body font-semibold text-ink">{{ t('dues.form.direction') }} <span aria-hidden="true" class="text-danger">*</span></legend>
      <div class="grid gap-3 sm:grid-cols-2">
        <label
          v-for="way in (['receivable', 'payable'] as const)"
          :key="way"
          class="flex min-h-11 items-start gap-3 rounded-field border px-4 py-3 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary"
          :class="[draft.direction === way ? 'border-primary bg-primary-soft' : 'border-muted/70 bg-ground', isFixed ? 'opacity-60' : 'cursor-pointer']"
        >
          <input v-model="draft.direction" type="radio" name="direction" :value="way" class="mt-0.5 size-5 shrink-0 accent-primary outline-none">
          <span class="flex flex-col">
            <span class="text-body font-semibold text-ink">{{ t(`dues.directions.${way}.of_all`) }}</span>
            <span class="text-caption text-muted">{{ t(`dues.directions.${way}.hint`) }}</span>
          </span>
        </label>
      </div>
      <p v-if="problem('direction', 'direction')" :id="`${id}-direction`" role="alert" class="mt-1.5 text-caption font-semibold text-danger">{{ problem('direction', 'direction') }}</p>
    </fieldset>

    <ContactPicker v-model="draft.contact" :label="t('dues.form.contact')" :flow="draft.direction === 'payable' ? 'out' : 'in'" required :disabled="isFixed" :error="problem('contact', 'contact_id')" />
    <UiInput v-model="draft.title" :label="t('dues.form.title')" :hint="t('dues.form.title_hint')" name="title" required autocomplete="off" :maxlength="150" :error="problem('title', 'title')" />
    <div class="grid items-start gap-5 sm:grid-cols-2">
      <MoneyInput v-model="draft.amount" v-model:invalid="amountInvalid" :currency="draft.currency ?? base" :label="t('dues.form.amount')" name="amount" required :error="problem('amount', 'amount', 'amount.amount')" />
      <CurrencyPicker v-model="draft.currency" :label="t('dues.form.currency')" name="currency" required :disabled="isFixed" :error="problem('currency', 'amount.currency')" />
    </div>
    <UiField v-slot="{ id: field, describedBy, invalid }" :label="t('dues.form.day')" :hint="t('dues.form.day_hint')" :error="dayIncomplete ? t('dues.form.day_incomplete') : form.fieldError('due_on')">
      <input
        :id="field"
        v-model="draft.due_on"
        type="date"
        name="due_on"
        :min="FIRST_DUE_DAY"
        :max="LAST_DUE_DAY"
        :aria-describedby="describedBy"
        :aria-invalid="invalid || undefined"
        class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
        :class="invalid ? 'border-danger' : 'border-muted/70'"
      >
    </UiField>
    <ContactNotesField v-model="draft.notes" :label="t('dues.form.notes')" :error="form.fieldError('notes')" />
    <div v-if="uploads" class="flex flex-col gap-1.5">
      <h2 class="text-body font-semibold text-ink">{{ t('dues.form.files') }}</h2>
      <AttachmentPicker :uploads="uploads" />
    </div>

    <UiNotice v-if="unsure" kind="attention" data-testid="due-unsure">
      <p>{{ t(`dues.form.unsure_${unsure}`) }}</p>
      <template v-if="unsure !== 'change'" #action>
        <!-- Beside this one, where everything typed stays. -->
        <a :href="localePath('/app/dues')" target="_blank" class="inline-flex min-h-11 items-center rounded-nav px-1 text-button text-primary underline-offset-4 hover:underline" data-testid="look-in-list">{{ t('dues.form.look') }}</a>
        <UiButton v-if="unsure === 'stuck'" variant="secondary" size="sm" :disabled="form.pending.value" data-testid="save-as-new" @click="saveAsNew">{{ t('dues.form.save_as_new') }}</UiButton>
      </template>
    </UiNotice>
    <UiNotice v-else-if="form.error.value && !fieldFailed" kind="danger" data-testid="due-form-error">{{ form.error.value }}</UiNotice>

    <div class="flex flex-wrap gap-3">
      <UiButton type="submit" :loading="form.pending.value" data-testid="due-save">{{ due ? t('common.save') : t('dues.form.add') }}</UiButton>
      <UiButton variant="secondary" :disabled="form.pending.value" data-testid="due-cancel" @click="$emit('cancel')">{{ t('common.cancel') }}</UiButton>
    </div>
    <UnsavedQuestion :guard="guard" />
  </form>
</template>
