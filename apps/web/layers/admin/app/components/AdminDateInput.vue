<script setup lang="ts">
// A day, with the browser's own calendar. The value is `YYYY-MM-DD`, or empty. While something is typed that is no day (yet),
// the value stays as it was, and the field says so once it is left. A form asks isDateHalfTyped() before it sends.
const model = defineModel<string>({ default: '' })

const props = withDefaults(defineProps<{ label: string; name: string; min?: string; max?: string; hint?: string; error?: string }>(), { min: undefined, max: undefined, hint: undefined, error: undefined })

const { t } = useI18n()

const typed = ref(model.value)
watch(model, (now) => (typed.value = now))

const isWrong = ref(false)
function read(event: Event): void {
  const field = event.target as HTMLInputElement
  const isHalfTyped = field.validity?.badInput ?? false
  // Not before the field is left: everybody types a day one part after the other.
  typed.value = field.value
  isWrong.value = isHalfTyped && (isWrong.value || event.type === 'blur')
  if (!isHalfTyped && field.value !== model.value) model.value = field.value
}
const wrong = computed(() => props.error ?? (isWrong.value ? t('admin.half_date') : undefined))
</script>

<template>
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="hint" :error="wrong">
    <input :id="id" v-model="typed" type="date" :name="name" :min="min || undefined" :max="max || undefined" :aria-describedby="describedBy" :aria-invalid="invalid || undefined" class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink" :class="invalid ? 'border-danger' : 'border-muted/70'" @input="read" @blur="read">
  </UiField>
</template>
