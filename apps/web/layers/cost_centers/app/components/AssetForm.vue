<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { CostCenter, CostCenterInput, CostCenterType } from '../types/cost-centers'

// Adds a car, a home or anything else with running costs, or changes one (`costCenter`).
//
//   reload   gets the newest version into `costCenter`: asked for when a change got no answer or was refused
const props = withDefaults(defineProps<{ costCenter?: CostCenter | null; reload?: () => Promise<void> }>(), { costCenter: null, reload: undefined })
const emit = defineEmits<{ saved: [costCenter: CostCenter]; cancel: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const stillHere = useStillHere()
const form = useFormSubmit()
const id = useId()

const fieldsOf = (one: CostCenter | null) => ({ type: one?.type ?? ('vehicle' as CostCenterType), name: one?.name ?? '', plate: one?.plate ?? '', model: one?.model ?? '' })
type Fields = ReturnType<typeof fieldsOf>
const draft = reactive<Fields>(fieldsOf(props.costCenter))
const filled = shallowRef<Fields>(fieldsOf(props.costCenter))
watch(
  () => props.costCenter,
  (one) => {
    if (!one) return
    const now = fieldsOf(one)
    followRecord(draft, filled.value, now)
    filled.value = now
  },
)
/** Only a car has a plate. What a record has stays in sight. */
const hasPlate = computed(() => draft.type === 'vehicle' || !!filled.value.plate)
const hasModel = computed(() => ['vehicle', 'equipment'].includes(draft.type) || !!filled.value.model)

const checked = ref(false)
const nameProblem = computed(() => (checked.value && !draft.name.trim() ? t('cost_centers.form.missing_name') : form.fieldError('name')))
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !['name', 'plate', 'model'].includes(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})
const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[type="submit"]'))?.focus()
}

const saved = ref(false)
const isDirty = computed(() => !saved.value && Object.keys(changedFields({ ...draft }, filled.value)).length > 0)
const guard = useUnsavedGuard(() => isDirty.value)
/** No answer came back: a new one may be there, a change may be made. */
const unsure = ref<'new' | 'change' | null>(null)

const input = (): CostCenterInput => ({ type: draft.type, name: draft.name.trim(), plate: (hasPlate.value && draft.plate.trim()) || null, model: (hasModel.value && draft.model.trim()) || null })
const changes = ({ type, name, plate, model }: CostCenter): Partial<CostCenterInput> => changedFields(input(), { type, name, plate, model })

async function send(): Promise<CostCenter> {
  const { costCenter: one } = props
  if (one && !Object.keys(changes(one)).length) return one
  try {
    return (await (one ? api.patch<ApiData<CostCenter>>(`/cost-centers/${one.id}`, changes(one)) : api.post<ApiData<CostCenter>>('/cost-centers', input()))).data
  } catch (cause) {
    if (one && isBehind(cause) && stillHere()) {
      await props.reload?.()
      await nextTick()
      // It was saved after all.
      if (isAnswerLost(cause) && props.costCenter && !Object.keys(changes(props.costCenter)).length) return props.costCenter
    }
    if (isAnswerLost(cause)) unsure.value = one ? 'change' : 'new'
    throw cause
  }
}
async function save(): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = true
  if (!draft.name.trim()) return toFirstError()
  unsure.value = null
  const { ok, value } = await form.run(send)
  if (!stillHere()) return
  if (!ok) return toFirstError()
  saved.value = true
  emit('saved', value)
}
</script>

<template>
  <form ref="element" class="flex max-w-xl flex-col gap-5" novalidate autocomplete="off" data-testid="asset-form" @submit.prevent="save">
    <fieldset>
      <legend class="mb-1.5 text-body font-semibold text-ink">{{ t('cost_centers.form.type') }}</legend>
      <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
        <label
          v-for="type in costCenterTypes"
          :key="type"
          class="relative flex min-h-[84px] cursor-pointer flex-col items-center justify-center gap-1 rounded-tile bg-surface px-2 py-3 text-center text-ink hover:bg-line has-checked:bg-primary-soft has-checked:text-primary-strong has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-primary"
        >
          <input v-model="draft.type" type="radio" :name="`${id}-type`" :value="type" class="absolute inset-0 cursor-pointer opacity-0" :data-testid="`type-${type}`">
          <UiIcon :name="costCenterIcon(type)" :size="24" />
          <span class="text-body font-bold break-words">{{ t(`cost_centers.types.${type}`) }}</span>
        </label>
      </div>
    </fieldset>
    <UiInput v-model="draft.name" name="name" required autocomplete="off" :maxlength="150" :label="t('cost_centers.form.name')" :hint="t(`cost_centers.form.name_hint.${draft.type}`)" :error="nameProblem" />
    <div v-if="hasPlate || hasModel" class="grid items-start gap-5 sm:grid-cols-2">
      <UiInput v-if="hasModel" v-model="draft.model" name="model" autocomplete="off" :maxlength="100" :label="t('cost_centers.form.model')" :hint="t(`cost_centers.form.model_hint.${draft.type === 'vehicle' ? 'vehicle' : 'other'}`)" :error="form.fieldError('model')" />
      <UiInput v-if="hasPlate" v-model="draft.plate" name="plate" autocomplete="off" :maxlength="30" :label="t('cost_centers.form.plate')" :error="form.fieldError('plate')" />
    </div>

    <UiNotice v-if="unsure" kind="attention" data-testid="asset-unsure">
      {{ t(unsure === 'new' ? 'cost_centers.form.unsure_new' : 'transactions.unsure.change') }}
      <template v-if="unsure === 'new'" #action>
        <a :href="localePath('/app/assets?show=all')" target="_blank" class="inline-flex min-h-11 items-center rounded-nav px-1 text-button text-primary underline-offset-4 hover:underline" data-testid="look-in-list">{{ t('transactions.unsure.look') }}</a>
      </template>
    </UiNotice>
    <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    <div class="flex flex-wrap gap-3">
      <UiButton type="submit" :loading="form.pending.value" data-testid="asset-save">{{ t(costCenter ? 'common.save' : 'cost_centers.form.add') }}</UiButton>
      <UiButton variant="secondary" :disabled="form.pending.value" data-testid="asset-cancel" @click="$emit('cancel')">{{ t('common.cancel') }}</UiButton>
    </div>
    <UnsavedQuestion :guard="guard" />
  </form>
</template>
