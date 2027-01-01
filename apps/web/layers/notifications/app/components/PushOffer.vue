<script setup lang="ts">
// Over the list: reminders can come to this device too. Until they do, or somebody closed it. The browser is asked only after a
// tap on "Turn on"; when it says no, how to allow it takes the place of the offer.
const { t } = useI18n()
const { status, pending, turnOn, howToAllow } = usePushHere()
const installer = useInstall()

const isHidden = ref(isPushOfferHidden())
const asked = ref(false)
const isShown = computed(() => !isHidden.value && (['off', 'install'].includes(status.value) || (asked.value && status.value === 'blocked')))

async function accept(): Promise<void> {
  if (status.value === 'install') return installer.install()
  asked.value = true
  await turnOn()
}
function close(): void {
  isHidden.value = true
  hidePushOffer()
}
</script>

<template>
  <section v-if="isShown" class="flex items-start gap-3.5 rounded-tile bg-primary-soft px-4 py-3.5 lg:items-center" :aria-label="t('notifications.push.offer')" data-testid="push-offer">
    <UiIcon name="bell" :size="22" class="mt-1 shrink-0 text-primary-strong lg:mt-0" />
    <div class="flex min-w-0 flex-1 flex-wrap items-center gap-x-3.5 gap-y-2.5">
      <div class="min-w-0 flex-1 basis-[200px]" role="status">
        <p class="text-body font-semibold text-ink">{{ t(status === 'blocked' ? 'notifications.push.blocked.title' : 'notifications.push.offer') }}</p>
        <p class="text-caption text-ink">{{ status === 'blocked' ? howToAllow : t(status === 'install' ? 'notifications.push.install' : 'notifications.push.no_amounts') }}</p>
      </div>
      <UiButton v-if="status !== 'blocked'" size="sm" :loading="pending" data-testid="push-on" @click="accept">{{ t(status === 'install' ? 'install.action' : 'notifications.push.turn_on') }}</UiButton>
    </div>
    <UiIconButton icon="x" :label="t('notifications.push.dismiss')" class="-my-1 -me-2 shrink-0" data-testid="push-dismiss" @click="close" />
  </section>
</template>
