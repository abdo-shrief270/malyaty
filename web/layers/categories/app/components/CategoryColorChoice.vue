<script setup lang="ts">
// The colour of a category: a small fixed palette (utils/category-colors.ts), or none. A colour from elsewhere (the
// API takes any) stays on offer as "the one it has". Radio buttons underneath, each with the name of its colour.
const model = defineModel<string | null>({ default: null })

defineProps<{ error?: string | null }>()

const { t } = useI18n()
const id = useId()

const first = model.value
const choices = computed(() => {
  const palette = categoryColors.map(({ key, value }) => ({ value: value as string | null, label: t(`categories.colors.${key}`) }))
  const own = first && !categoryColors.some(({ value }) => value === first) ? [{ value: first, label: t('categories.colors.own') }] : []
  return [...own, ...palette, { value: null, label: t('categories.colors.none') }]
})
const current = computed(() => choices.value.find((choice) => choice.value === model.value)?.label ?? '')
</script>

<template>
  <fieldset>
    <legend class="float-start text-body font-semibold text-ink">{{ t('categories.form.color') }}</legend>
    <p class="ms-2 inline text-body text-muted" aria-hidden="true" data-testid="color-current">{{ current }}</p>
    <div class="clear-both flex flex-wrap gap-1 pt-1.5" data-testid="color-choice">
      <label
        v-for="choice in choices"
        :key="choice.value ?? 'none'"
        class="relative inline-flex size-11 cursor-pointer items-center justify-center rounded-full border-2 border-transparent hover:border-line has-checked:border-ink has-focus-visible:outline-2 has-focus-visible:outline-primary"
        :title="choice.label"
      >
        <input v-model="model" type="radio" :name="`${id}-color`" :value="choice.value" :aria-label="choice.label" class="absolute inset-0 cursor-pointer rounded-full opacity-0">
        <span v-if="choice.value" class="size-7 rounded-full" :style="{ backgroundColor: choice.value }" />
        <UiIcon v-else name="x" :size="22" class="text-muted" />
      </label>
    </div>
    <p v-if="error" class="text-caption font-semibold text-danger" role="alert">{{ error }}</p>
  </fieldset>
</template>
