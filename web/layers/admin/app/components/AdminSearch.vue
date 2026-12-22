<script setup lang="ts">
// A search field that waits for a pause in the typing before the list loads again; Enter does not wait.
const model = defineModel<string>({ default: '' })

defineProps<{ label: string; hint?: string }>()

const text = ref(model.value)
let timer: number | undefined
// What this field sent last. When it comes back as the new value, the field may already hold more letters.
let sent: string | null = null

function apply(): void {
  window.clearTimeout(timer)
  const next = text.value.trim()
  if (next === model.value) return
  sent = next
  model.value = next
}

watch(text, () => {
  window.clearTimeout(timer)
  timer = window.setTimeout(apply, 350)
})
// Changed from outside: the filters were cleared, or "back" brought another address.
watch(model, (value) => {
  const echo = value === sent
  sent = null
  if (echo) return
  if (value !== text.value.trim()) text.value = value
})
onBeforeUnmount(() => window.clearTimeout(timer))
</script>

<template>
  <form role="search" @submit.prevent="apply">
    <!-- 100 characters is what the API accepts. -->
    <UiInput v-model="text" :label="label" :hint="hint" type="search" name="search" dir="auto" :maxlength="100" />
  </form>
</template>
