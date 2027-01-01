<script setup lang="ts">
// A field to choose the department something is for, as <BranchPicker>. A part stands under its department, with that one's name.
const model = defineModel<string | null>({ default: null })
withDefaults(defineProps<{ label: string; hint?: string; error?: string }>(), { hint: undefined, error: undefined })

const { t } = useI18n()
const list = useDepartmentChoices()

const options = computed(() => {
  const found = list.data.value ?? []
  const all = found.filter((one) => !one.is_archived || one.id === model.value).map((one) => ({ value: one.id, label: departmentPath(one, found) }))
  const isUnknown = !!model.value && !list.pending.value && !all.some((option) => option.value === model.value)
  return isUnknown ? [{ value: model.value!, label: t('transactions.form.no_name') }, ...all] : all
})
</script>

<template>
  <div>
    <UiSelect :model-value="model ?? ''" name="department" :label="label" :options="options" :placeholder="t(list.pending.value ? 'states.loading' : 'departments.picker.none')" :hint="hint" :error="error" @update:model-value="(id: string) => (model = id || null)" />
    <p v-if="list.error.value" role="alert" class="mt-1 flex flex-wrap items-center gap-x-2 text-caption text-muted">
      {{ t('departments.picker.failed') }}
      <UiButton variant="link" data-testid="departments-retry" @click="list.reload()">{{ t('states.retry') }}</UiButton>
    </p>
  </div>
</template>
