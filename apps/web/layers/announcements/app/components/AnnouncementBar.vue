<script setup lang="ts">
// The line over every page under /app (registerTopLine()). The live region stays when it is empty, so that a screen reader says
// what comes into it.
const { locale } = useI18n()
const localePath = useLocalePath()
const router = useRouter()
const { capabilities } = useCapabilities()
const line = useAnnouncementLine()

const item = computed(() => line.shown.value)

/** Where "See it" leads, or null: a page that this build or this workspace does not have is no place to send anybody. */
const to = computed(() => {
  const path = item.value?.opens
  if (!path?.startsWith('/app/') || !router.resolve(path).matched.length) return null
  const page = announcementPageOf(path)
  if (!page || capabilities.value?.nav.some((entry) => entry.route === page.path)) return localePath(path)
  // It is switched off here and can be switched on: where the faded entry under "More" leads as well.
  const module = capabilities.value?.nav_more.find((entry) => entry.key === page.key)?.module
  return module ? localePath({ path: '/app/settings/features', hash: `#module-${module}` }) : null
})

// "Seen" when it was on the screen: a tab in the background does not show anything to anybody.
const element = useTemplateRef<HTMLElement>('element')
watch(
  [element, item],
  ([shown], _before, onCleanup) => {
    if (!shown) return
    const observer = new IntersectionObserver((entries) => entries.some((entry) => entry.isIntersecting) && line.seen())
    observer.observe(shown)
    onCleanup(() => observer.disconnect())
  },
  { flush: 'post', immediate: true },
)

async function close(): Promise<void> {
  const closing = line.close()
  await keepFocus('#main')
  await closing
}
</script>

<template>
  <div role="status" class="print:hidden" data-testid="announcement">
    <div v-if="item" ref="element" class="w-full max-w-[1240px] px-5 pt-6 lg:px-8 lg:pt-7">
      <AnnouncementLine :text="locale === 'ar' ? item.text.ar : item.text.en" :to="to" :closable="!line.isActing.value" @close="close" />
    </div>
  </div>
</template>
