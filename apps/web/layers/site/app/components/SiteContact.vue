<script setup lang="ts">
// "Write to us at ...", with the address as a link.
const { t } = useI18n()
const { email } = useOperator()
</script>

<template>
  <i18n-t v-if="email" keypath="site.contact.email" tag="p" scope="global" class="text-body text-ink" data-testid="contact-email">
    <template #email><a :href="`mailto:${email}`" class="font-semibold text-primary hover:text-primary-strong"><span class="ltr-run">{{ email }}</span></a></template>
  </i18n-t>
  <p v-else class="text-body text-attention" data-testid="contact-missing">{{ t('site.contact.missing') }}</p>
</template>
