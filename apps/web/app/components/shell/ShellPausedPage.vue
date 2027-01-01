<script setup lang="ts">
import { CirclePause } from '@lucide/vue'
import type { PausedPage } from '../../composables/usePausedPage'

// In the place of a page whose feature is stopped for everybody for now (usePausedPage()): what we tell people, and a way
// home. `besideForm`: over the page, because something typed in it is not saved yet.
const props = defineProps<{ paused: PausedPage; besideForm?: boolean }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const labels = useLabels()
const { refresh, recheckPaused, error } = useCapabilities()

const title = computed(() => t('paused.title', { name: labels.moduleName(props.paused.module) }))
useHead({ title })

// What had the focus went away with the page.
const root = ref<HTMLElement | null>(null)
usePageFocus(root)

const asking = ref(false)
const isStill = ref(false)
async function check(): Promise<void> {
  asking.value = true
  isStill.value = false
  await refresh({ fresh: true })
  asking.value = false
  // When it is back, this is gone; without an answer the layout says so.
  isStill.value = !error.value
  // The button was off meanwhile.
  await keepFocus('[data-testid="paused-again"]')
}
// It can be back for a while: nobody looked since.
onMounted(() => recheckPaused({ now: true }))
// The message is in the language it was asked for in.
watch(locale, () => void refresh({ fresh: true }))
</script>

<template>
  <UiNotice v-if="besideForm" kind="attention" :title="title" class="mb-[22px]" data-testid="paused-notice">
    <p dir="auto">{{ paused.message ?? t('paused.text') }}</p>
    <p>{{ t('paused.unsaved') }}</p>
    <template #action>
      <UiButton variant="secondary" size="sm" :loading="asking" data-testid="paused-again" @click="check">{{ t('paused.again') }}</UiButton>
      <UiButton variant="secondary" size="sm" :to="localePath('/app')">{{ t('paused.home') }}</UiButton>
      <p role="status" class="self-center text-caption text-muted">{{ isStill ? t('paused.still') : '' }}</p>
    </template>
  </UiNotice>
  <section v-else ref="root" tabindex="-1" class="mx-auto flex max-w-lg flex-col items-center gap-4 px-2 py-12 text-center focus:outline-none lg:py-20" data-testid="paused-page">
    <span class="inline-flex size-16 items-center justify-center rounded-full bg-primary-soft text-primary-strong"><UiIcon :icon="CirclePause" :size="30" /></span>
    <h1 class="text-page-title text-ink" data-testid="page-title">{{ title }}</h1>
    <p class="text-body break-words text-ink" dir="auto" data-testid="paused-message">{{ paused.message ?? t('paused.text') }}</p>
    <div class="mt-2 flex flex-wrap justify-center gap-3">
      <UiButton :to="localePath('/app')" data-testid="paused-home">{{ t('paused.home') }}</UiButton>
      <UiButton variant="secondary" :loading="asking" data-testid="paused-again" @click="check">{{ t('paused.again') }}</UiButton>
    </div>
    <p role="status" class="text-caption text-muted">{{ isStill ? t('paused.still') : '' }}</p>
  </section>
</template>
