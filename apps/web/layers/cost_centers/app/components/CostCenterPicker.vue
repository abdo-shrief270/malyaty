<script setup lang="ts">
import type { CostCenter } from '../types/cost-centers'

// A field to choose the car, or another thing with running costs, that something is for. The value holds `{ id, name }` or null; send
// the id. The list loads by itself: there are only a few.
//
//   <CostCenterPicker v-model="costCenter" :label="t('transactions.form.cost_center')" :error="form.fieldError('cost_center_id')" />
//
//   required   no way to leave it empty
//   label, hint, error   as on <UiSelect>
//
// Archived ones are left out, except the one the record has already.
const model = defineModel<Pick<CostCenter, 'id' | 'name'> | null>({ default: null })
withDefaults(defineProps<{ label: string; hint?: string; error?: string; required?: boolean }>(), { hint: undefined, error: undefined, required: false })

const { t } = useI18n()
const list = useCostCenterChoices()

const options = computed(() => {
  const all = (list.data.value ?? []).map(({ id, name }) => ({ value: id, label: name }))
  const own = model.value
  return own && !all.some((option) => option.value === own.id) ? [{ value: own.id, label: own.name }, ...all] : all
})
function choose(id: string): void {
  const found = list.data.value?.find((one) => one.id === id)
  if (id === model.value?.id) return
  model.value = found ? { id: found.id, name: found.name } : null
}
</script>

<template>
  <div>
    <UiSelect :model-value="model?.id ?? ''" name="cost_center" :label="label" :options="options" :placeholder="t(list.pending.value ? 'states.loading' : required ? 'cost_centers.picker.choose' : 'cost_centers.picker.none')" :hint="hint" :error="error" :required="required" data-testid="cost-center-picker" @update:model-value="choose" />
    <p v-if="list.error.value" role="alert" class="mt-1 flex flex-wrap items-center gap-x-2 text-caption text-muted">
      {{ t('cost_centers.picker.failed') }}
      <UiButton variant="link" data-testid="cost-centers-retry" @click="list.reload()">{{ t('states.retry') }}</UiButton>
    </p>
  </div>
</template>
