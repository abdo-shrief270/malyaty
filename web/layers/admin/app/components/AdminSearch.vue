<script setup lang="ts">
// A search field that waits for a pause in the typing before the list loads again; Enter does not wait.
const model = defineModel<string>({ default: '' })

defineProps<{ label: string; hint?: string }>()

const text = ref(model.value)
let timer: number | undefined

function apply(): void {
  window.clearTimeout(timer)
  if (text.value.trim() !== model.value) model.value = text.value.trim()
}

watch(text, () => {
  window.clearTimeout(timer)
  timer = window.setTimeout(apply, 350)
})
// Changed from outside: the filters were cleared, or "back" brought another address.
watch(model, (value) => {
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
