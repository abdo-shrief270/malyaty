<script setup lang="ts">
// How to put the app on the home screen by hand, where the browser has no question of its own to open (every browser on
// an iPhone, Firefox on Android). The words in quotes are the ones on the phone's own buttons.
const { t } = useI18n()
const { phone, stepsOpen } = useInstall()
const steps = computed(() => ['one', 'two', 'three'].map((step) => t(`install.${phone ?? 'android'}.${step}`)))
</script>

<template>
  <UiDialog v-model:open="stepsOpen" :title="t('install.steps_title')">
    <ol class="flex flex-col gap-3" data-testid="install-steps">
      <li v-for="(step, index) in steps" :key="index" class="flex items-start gap-3 text-body text-ink">
        <span class="inline-flex size-7 shrink-0 items-center justify-center rounded-full bg-primary-soft text-caption font-bold text-primary-strong" aria-hidden="true">{{ index + 1 }}</span>
        <span class="pt-0.5">{{ step }}</span>
      </li>
    </ol>
    <p class="text-body text-muted">{{ t(`install.${phone ?? 'android'}.after`) }}</p>
    <template #actions>
      <UiButton data-testid="install-steps-close" @click="stepsOpen = false">{{ t('install.done') }}</UiButton>
    </template>
  </UiDialog>
</template>
