<script setup lang="ts">
import type { ApiData, Money } from '~/types/api'
import type { ProjectBillingType, ProjectInput, ProjectSaved, ProjectStatus, ProjectWithMilestones } from '../types/projects'

// Starts a project, or changes one (`project`). A change sends only what is different.
//
//   reload   gets the newest version into `project`: asked for when a change got no answer or was refused
const props = withDefaults(defineProps<{ project?: ProjectWithMilestones | null; reload?: () => Promise<void> }>(), { project: null, reload: undefined })
const emit = defineEmits<{ saved: [project: ProjectWithMilestones]; cancel: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { capabilities } = useCapabilities()
const { current: workspace } = useWorkspaces()
const modules = useProjectModules()
const stillHere = useStillHere()
const form = useFormSubmit()
const id = useId()

const base = computed(() => workspace.value?.base_currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')

const fieldsOf = (project: ProjectWithMilestones | null) => ({
  name: project?.name ?? '',
  contact: project?.contact ?? null,
  status: project?.status ?? ('active' as ProjectStatus),
  billing: project?.billing_type ?? ('fixed' as ProjectBillingType),
  currency: project?.currency ?? (base.value as string | null),
  price: project?.contract_amount?.amount ?? null,
  rate: project?.hourly_rate?.amount ?? null,
  budget: project?.budget?.amount ?? null,
  starts_on: project?.starts_on ?? '',
  ends_on: project?.ends_on ?? '',
  notes: project?.notes ?? '',
})
type Fields = ReturnType<typeof fieldsOf>
const draft = reactive<Fields>(fieldsOf(props.project))
const filled = shallowRef<Fields>(fieldsOf(props.project))
watch(
  () => props.project,
  (project) => {
    if (!project) return
    const now = fieldsOf(project)
    followRecord(draft, filled.value, now)
    filled.value = now
  },
)

const isFixed = computed(() => draft.billing === 'fixed')
const currency = computed(() => draft.currency ?? base.value)
const isBilled = computed(() => props.project?.is_billed ?? false)
const invalid = reactive({ price: false, rate: false, budget: false })
/** What few people need. It is open when something in it is filled in, or wrong. */
const isMoreOpen = ref(!!props.project && !!(props.project.budget || props.project.starts_on || props.project.ends_on || props.project.notes || (props.project.billing_type === 'fixed' && props.project.hourly_rate)))

// --- what is wrong --------------------------------------------------------------------------------------------------------
const checked = ref(false)
const incomplete = reactive({ starts_on: false, ends_on: false })
watch(() => draft.starts_on, () => (incomplete.starts_on = false))
watch(() => draft.ends_on, () => (incomplete.ends_on = false))
const amountProblem = (name: 'price' | 'rate' | 'budget', required: string | null = null): string | null => {
  const amount = draft[name]
  if (invalid[name]) return t('currency.money.number')
  if (amount === null) return required
  return amount <= 0 ? t('transactions.form.missing.zero') : amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null
}
const dayProblem = (name: 'starts_on' | 'ends_on'): string | null => (incomplete[name] || (draft[name] && !isDueDay(draft[name])) ? t('transactions.form.missing.day') : null)
const problems = computed(() => ({
  name: draft.name.trim() ? null : t('projects.form.missing.name'),
  contact: draft.contact ? null : t('projects.form.missing.contact'),
  currency: draft.currency ? null : t('projects.form.missing.currency'),
  price: isFixed.value ? amountProblem('price') : null,
  rate: amountProblem('rate', isFixed.value ? null : t('projects.form.missing.rate')),
  budget: amountProblem('budget'),
  starts_on: dayProblem('starts_on'),
  ends_on: dayProblem('ends_on') ?? (draft.starts_on && draft.ends_on && draft.ends_on < draft.starts_on ? t('projects.form.missing.ends_before') : null),
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const inMore = /^(hourly_rate|budget|starts_on|ends_on|notes|status)/
const shownNames = /^(name|contact_id|status|billing_type|currency|(contract_amount|hourly_rate|budget)(\..+)?|starts_on|ends_on|notes)$/
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !shownNames.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})
const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  const now = problems.value
  if ((checked.value && (now.budget || now.starts_on || now.ends_on || (isFixed.value && now.rate))) || Object.keys(form.fieldErrors.value).some((name) => inMore.test(name))) isMoreOpen.value = true
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[type="submit"]'))?.focus()
}

// --- saving ---------------------------------------------------------------------------------------------------------------
const saved = ref(false)
const isDirty = computed(() => !saved.value && (invalid.price || invalid.rate || invalid.budget || Object.keys(changedFields({ ...draft }, filled.value)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)
/** No answer came back: a new one may be there, a change may be made. */
const unsure = ref<'new' | 'change' | null>(null)

const money = (amount: number | null): Money | null => (amount === null ? null : { amount, currency: currency.value })
const input = (): ProjectInput => ({
  contact_id: draft.contact!.id,
  name: draft.name.trim(),
  status: draft.status,
  billing_type: draft.billing,
  currency: currency.value,
  contract_amount: isFixed.value ? money(draft.price) : null,
  hourly_rate: money(draft.rate),
  budget: money(draft.budget),
  starts_on: draft.starts_on || null,
  ends_on: draft.ends_on || null,
  notes: draft.notes.trim() || null,
})
const changes = (project: ProjectWithMilestones): Partial<ProjectInput> =>
  changedFields(input(), {
    contact_id: project.contact.id,
    name: project.name,
    status: project.status,
    billing_type: project.billing_type,
    currency: project.currency,
    contract_amount: project.contract_amount,
    hourly_rate: project.hourly_rate,
    budget: project.budget,
    starts_on: project.starts_on,
    ends_on: project.ends_on,
    notes: project.notes,
  })

async function create(): Promise<ProjectSaved> {
  try {
    return await api.post<ProjectSaved>('/projects', input())
  } catch (cause) {
    // Nothing keeps the API from adding it twice.
    if (isAnswerLost(cause)) unsure.value = 'new'
    throw cause
  }
}
async function change(project: ProjectWithMilestones): Promise<ProjectSaved | ApiData<ProjectWithMilestones>> {
  const changed = changes(project)
  if (!Object.keys(changed).length) return { data: project }
  try {
    return await api.patch<ProjectSaved>(`/projects/${project.id}`, changed)
  } catch (cause) {
    if (isBehind(cause) && stillHere()) {
      await props.reload?.()
      await nextTick()
      // It was saved after all.
      if (isAnswerLost(cause) && props.project && !Object.keys(changes(props.project)).length) return { data: props.project }
    }
    if (isAnswerLost(cause)) unsure.value = 'change'
    throw cause
  }
}

async function save(): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = true
  for (const name of ['starts_on', 'ends_on'] as const) incomplete[name] = element.value?.querySelector<HTMLInputElement>(`[name="${name}"]`)?.validity?.badInput ?? false
  if (Object.values(problems.value).some(Boolean)) return toFirstError()
  unsure.value = null
  const { ok, value } = await form.run(() => (props.project ? change(props.project) : create()))
  if (!stillHere()) return
  if (!ok) return toFirstError()
  saved.value = true
  if ('meta' in value) void modules.noteSwitchedOn(value.meta.modules_enabled)
  emit('saved', value.data)
}

const statuses = computed(() => (['lead', 'active', 'paused', 'done', 'cancelled'] as const).map((value) => ({ value, label: t(`projects.statuses.${value}`) })))
const dayClasses = 'min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink'
</script>

<template>
  <form ref="element" class="flex max-w-xl flex-col gap-5" novalidate autocomplete="off" data-testid="project-form" @submit.prevent="save">
    <UiNotice v-if="isBilled" data-testid="project-billed">{{ t('projects.form.billed') }}</UiNotice>
    <UiInput v-model="draft.name" :label="t('projects.form.name')" :hint="t('projects.form.name_hint')" name="name" required autocomplete="off" :maxlength="150" :error="problem('name', 'name')" />
    <ContactPicker v-model="draft.contact" :label="t('projects.form.contact')" flow="in" role="client" required :disabled="isBilled" :error="problem('contact', 'contact_id')" />

    <fieldset>
      <legend class="mb-1.5 text-body font-semibold text-ink">{{ t('projects.form.billing') }}</legend>
      <div class="grid gap-2 sm:grid-cols-2">
        <label
          v-for="billing in (['fixed', 'hourly'] as const)"
          :key="billing"
          class="flex min-h-11 cursor-pointer items-start gap-3 rounded-field border px-4 py-3 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary"
          :class="draft.billing === billing ? 'border-primary bg-primary-soft' : 'border-muted/70 bg-ground'"
        >
          <input v-model="draft.billing" type="radio" name="billing" :value="billing" class="mt-0.5 size-5 shrink-0 accent-primary outline-none">
          <span class="flex flex-col">
            <span class="text-body font-semibold text-ink">{{ t(`projects.form.billings.${billing}.title`) }}</span>
            <span class="text-caption text-muted">{{ t(`projects.form.billings.${billing}.hint`) }}</span>
          </span>
        </label>
      </div>
      <p v-if="form.fieldError('billing_type')" role="alert" class="mt-1.5 text-caption font-semibold text-danger">{{ form.fieldError('billing_type') }}</p>
    </fieldset>

    <div class="grid items-start gap-5 sm:grid-cols-2">
      <MoneyInput
        v-if="isFixed"
        key="price"
        v-model="draft.price"
        v-model:invalid="invalid.price"
        :currency="currency"
        :label="t('projects.form.price')"
        :hint="t('projects.form.price_hint')"
        name="price"
        :error="problem('price', 'contract_amount', 'contract_amount.amount', 'contract_amount.currency')"
      />
      <MoneyInput v-else key="rate" v-model="draft.rate" v-model:invalid="invalid.rate" :currency="currency" :label="t('projects.form.rate')" name="rate" required :error="problem('rate', 'hourly_rate', 'hourly_rate.amount', 'hourly_rate.currency')" />
      <CurrencyPicker v-model="draft.currency" :label="t('projects.form.currency')" name="currency" required :disabled="isBilled" :error="problem('currency', 'currency')" />
    </div>

    <div>
      <UiButton variant="secondary" size="sm" :aria-expanded="isMoreOpen" :aria-controls="isMoreOpen ? `${id}-more` : undefined" data-testid="project-more" @click="isMoreOpen = !isMoreOpen">
        {{ t('projects.form.more') }}
        <UiIcon name="chevron-down" :size="20" class="transition-transform motion-reduce:transition-none" :class="{ 'rotate-180': isMoreOpen }" />
      </UiButton>
    </div>
    <div v-if="isMoreOpen" :id="`${id}-more`" class="flex flex-col gap-5">
      <UiSelect v-model="draft.status as string" :label="t('projects.form.status')" :options="statuses" name="status" :error="form.fieldError('status')" />
      <div class="grid items-start gap-5 sm:grid-cols-2">
        <UiField v-for="name in (['starts_on', 'ends_on'] as const)" :key="name" v-slot="{ id: field, describedBy, invalid: isWrong }" :label="t(`projects.form.${name}`)" :error="problem(name, name)">
          <input :id="field" v-model="draft[name]" type="date" :name="name" :min="FIRST_DUE_DAY" :max="LAST_DUE_DAY" :aria-describedby="describedBy" :aria-invalid="isWrong || undefined" :class="[dayClasses, isWrong ? 'border-danger' : 'border-muted/70']">
        </UiField>
        <MoneyInput
          v-if="isFixed"
          key="rate"
          v-model="draft.rate"
          v-model:invalid="invalid.rate"
          :currency="currency"
          :label="t('projects.form.extra_rate')"
          :hint="t('projects.form.extra_rate_hint')"
          name="rate"
          :error="problem('rate', 'hourly_rate', 'hourly_rate.amount', 'hourly_rate.currency')"
        />
        <MoneyInput v-model="draft.budget" v-model:invalid="invalid.budget" :currency="currency" :label="t('projects.form.budget')" :hint="t('projects.form.budget_hint')" name="budget" :error="problem('budget', 'budget', 'budget.amount', 'budget.currency')" />
      </div>
      <ContactNotesField v-model="draft.notes" :label="t('projects.form.notes')" :hint="t('projects.form.notes_hint')" :error="form.fieldError('notes')" />
    </div>

    <UiNotice v-if="unsure" kind="attention" data-testid="project-unsure">
      {{ t(`projects.unsure.${unsure}`) }}
      <template v-if="unsure === 'new'" #action>
        <a :href="localePath('/app/projects')" target="_blank" class="inline-flex min-h-11 items-center rounded-nav px-1 text-button text-primary underline-offset-4 hover:underline" data-testid="look-in-list">{{ t('projects.unsure.look') }}</a>
      </template>
    </UiNotice>
    <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>

    <div class="flex flex-wrap gap-3">
      <UiButton type="submit" :loading="form.pending.value" data-testid="project-save">{{ project ? t('common.save') : t('projects.form.add') }}</UiButton>
      <UiButton variant="secondary" :disabled="form.pending.value" data-testid="project-cancel" @click="$emit('cancel')">{{ t('common.cancel') }}</UiButton>
    </div>
    <UnsavedQuestion :guard="guard" />
  </form>
</template>
