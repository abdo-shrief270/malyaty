<script setup lang="ts">
// A modal dialog on the platform's <dialog>: focus stays inside, Escape closes it, and focus returns to what
// opened it. Bind with v-model:open.
const open = defineModel<boolean>('open', { default: false })

withDefaults(defineProps<{ title: string; description?: string }>(), { description: undefined })

const element = ref<HTMLDialogElement | null>(null)
const id = useId()

function sync(): void {
  const dialog = element.value
  if (!dialog) return
  if (open.value && !dialog.open) dialog.showModal()
  else if (!open.value && dialog.open) dialog.close()
}

watch(open, sync, { flush: 'post' })
onMounted(sync)

// A click on the scrim (the dialog element itself, outside its content box) closes it.
function onClick(event: MouseEvent): void {
  if (event.target === element.value) open.value = false
}
</script>

<template>
  <dialog
    ref="element"
    class="m-auto w-[min(32rem,calc(100vw-2rem))] rounded-card bg-ground p-0 text-ink"
    :aria-labelledby="`${id}-title`"
    :aria-describedby="description ? `${id}-description` : undefined"
    @close="open = false"
    @click="onClick"
  >
    <div class="flex flex-col gap-4 p-6">
      <h2 :id="`${id}-title`" class="text-section text-ink">{{ title }}</h2>
      <p v-if="description" :id="`${id}-description`" class="text-body text-muted">{{ description }}</p>
      <slot />
      <div v-if="$slots.actions" class="flex flex-wrap justify-end gap-3 pt-2"><slot name="actions" /></div>
    </div>
  </dialog>
</template>
