<script setup lang="ts">
// On the home page of a phone's browser: the app can sit on the home screen. Until it is installed or closed.
const { t } = useI18n()
const { suggested, install, hide } = useInstall()
</script>

<template>
  <UiNotice v-if="suggested" :title="t('install.title')" class="mb-[22px]" data-testid="install-notice">
    {{ t('install.text') }}
    <template #action>
      <UiButton size="sm" data-testid="install-now" @click="install">{{ t('install.action') }}</UiButton>
      <UiButton size="sm" variant="secondary" data-testid="install-later" @click="hide">{{ t('install.later') }}</UiButton>
    </template>
  </UiNotice>
</template>
