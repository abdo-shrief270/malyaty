<script setup lang="ts">
import { ArrowLeft } from '@lucide/vue'

// Back to the list a detail page belongs to. Coming from that list, it goes back in the history, which keeps the
// filters that were set there.
const props = defineProps<{ to: string; label: string }>()

const router = useRouter()

function back(event: MouseEvent, navigate: (event?: MouseEvent) => unknown): void {
  const previous = (window.history.state as { back?: unknown } | null)?.back
  if (event.metaKey || event.ctrlKey || event.shiftKey || typeof previous !== 'string' || previous.split('?')[0] !== props.to) {
    navigate(event)
    return
  }
  event.preventDefault()
  router.back()
}
</script>

<template>
  <NuxtLink v-slot="{ href, navigate }" :to="to" custom>
    <a :href="href ?? undefined" class="mb-2 inline-flex min-h-11 items-center gap-2 rounded-nav text-body font-semibold text-primary hover:text-primary-strong" data-testid="back" @click="back($event, navigate)">
      <UiIcon :icon="ArrowLeft" :size="20" directional />
      {{ label }}
    </a>
  </NuxtLink>
</template>
