<script setup lang="ts">
// The icon of a category: the one it has, and a button that opens a searchable list of all of them, each with its
// name. Radio buttons underneath, so the arrow keys work.
const model = defineModel<string | null>({ default: null })

const props = defineProps<{ color?: string | null; error?: string | null }>()

const { t, te } = useI18n()
const id = useId()
const open = ref(false)
const query = ref('')

const labelOf = (name: string): string => (te(`categories.icons.${name}`) ? t(`categories.icons.${name}`) : name)
const current = computed(() => (model.value && resolveIcon(model.value) ? labelOf(model.value) : t('categories.form.no_icon')))
const shown = computed(() => {
  const wanted = searchKey(query.value)
  return categoryIconChoices.filter((name) => searchKey(`${labelOf(name)} ${name}`).includes(wanted))
})
</script>

<template>
  <div class="flex flex-col gap-2" role="group" :aria-labelledby="`${id}-label`">
    <span :id="`${id}-label`" class="text-body font-semibold text-ink">{{ t('categories.form.icon') }}</span>
    <div class="flex items-center gap-3">
      <span class="inline-flex size-12 items-center justify-center rounded-full bg-surface"><CategoryIcon :icon="model" :color="props.color" size="sm" /></span>
      <span class="min-w-0 flex-1 text-body break-words text-ink" data-testid="icon-current">{{ current }}</span>
      <UiButton variant="secondary" size="sm" :aria-expanded="open" :aria-controls="`${id}-list`" data-testid="icon-toggle" @click="open = !open">
        {{ open ? t('categories.form.icon_close') : t('categories.form.icon_change') }}
      </UiButton>
    </div>
    <p v-if="error" class="text-caption font-semibold text-danger" role="alert">{{ error }}</p>
    <div v-if="open" :id="`${id}-list`" class="flex flex-col gap-2 rounded-tile bg-surface p-3" data-testid="icon-choice">
      <UiInput v-model="query" type="search" :label="t('categories.form.icon_search')" hide-label :placeholder="t('categories.form.icon_search')" dir="auto" name="icon_search" @keydown.enter.prevent />
      <div role="radiogroup" :aria-label="t('categories.form.icon')" class="grid max-h-60 grid-cols-3 gap-1 overflow-y-auto p-1 sm:grid-cols-4">
        <label
          v-for="name in shown"
          :key="name"
          class="relative flex min-h-[76px] cursor-pointer flex-col items-center justify-center gap-1 rounded-nav px-1 py-2 text-center text-nav text-ink hover:bg-line has-checked:bg-primary-soft has-checked:text-primary-strong has-focus-visible:outline-2 has-focus-visible:outline-primary"
        >
          <input v-model="model" type="radio" :name="`${id}-icon`" :value="name" class="absolute inset-0 cursor-pointer opacity-0">
          <UiIcon :name="name" />
          <span class="max-w-full break-words">{{ labelOf(name) }}</span>
        </label>
      </div>
      <p v-if="!shown.length" role="status" class="px-1 text-body text-muted">{{ t('categories.form.icon_none') }}</p>
    </div>
  </div>
</template>
