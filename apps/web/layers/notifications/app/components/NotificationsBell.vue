<script setup lang="ts">
// The way to the notifications, with how many are not read. On every page, so it is what keeps the number: it asks when the app
// opens and when it comes to the front, at most once a minute, and never while the app is in the background.
const { t } = useI18n()
const localePath = useLocalePath()
const { currentId } = useWorkspaces()
const { unread, ask, wait } = useNotificationCount()

let timer: ReturnType<typeof setTimeout> | undefined
function plan(): void {
  clearTimeout(timer)
  if (document.visibilityState !== 'visible' || !currentId.value) return
  timer = setTimeout(async () => {
    await ask()
    plan()
  }, wait())
}
onMounted(() => {
  plan()
  document.addEventListener('visibilitychange', plan)
})
onBeforeUnmount(() => {
  clearTimeout(timer)
  document.removeEventListener('visibilitychange', plan)
})
watch(currentId, plan)

const label = computed(() => (unread.value ? t('notifications.bell', { count: unread.value }) : t('notifications.title')))
</script>

<template>
  <span v-if="currentId" class="relative inline-flex">
    <UiIconButton icon="bell" :label="label" :to="localePath('/app/notifications')" data-testid="bell" />
    <span
      v-if="unread"
      class="pointer-events-none absolute -end-1.5 -top-1 inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-primary px-1 text-nav font-bold tabular-nums text-white"
      aria-hidden="true"
      data-testid="bell-count"
    ><span class="ltr-run">{{ unread > 99 ? '99+' : unread }}</span></span>
  </span>
</template>
