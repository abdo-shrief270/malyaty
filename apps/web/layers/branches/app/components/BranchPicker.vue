<script setup lang="ts">
// A field to choose the branch something belongs to. The value is its id, or null. The list loads by itself, unless the parent has
// it already (`list`). Archived ones are left out, except the one the record has.
const model = defineModel<string | null>({ default: null })
const props = withDefaults(defineProps<{ label: string; hint?: string; error?: string; list?: ReturnType<typeof useBranchChoices> }>(), { hint: undefined, error: undefined, list: undefined })

const { t } = useI18n()
const list = props.list ?? useBranchChoices()

const options = computed(() => {
  const all = (list.data.value ?? []).filter((one) => !one.is_archived || one.id === model.value).map(({ id, name }) => ({ value: id, label: name }))
  const isUnknown = !!model.value && !list.pending.value && !all.some((option) => option.value === model.value)
  return isUnknown ? [{ value: model.value!, label: t('transactions.form.no_name') }, ...all] : all
})
</script>

<template>
  <div>
    <UiSelect :model-value="model ?? ''" name="branch" :label="label" :options="options" :placeholder="t(list.pending.value ? 'states.loading' : 'branches.picker.none')" :hint="hint" :error="error" @update:model-value="(id: string) => (model = id || null)" />
    <p v-if="list.error.value" role="alert" class="mt-1 flex flex-wrap items-center gap-x-2 text-caption text-muted">
      {{ t('branches.picker.failed') }}
      <UiButton variant="link" data-testid="branches-retry" @click="list.reload()">{{ t('states.retry') }}</UiButton>
    </p>
  </div>
</template>
