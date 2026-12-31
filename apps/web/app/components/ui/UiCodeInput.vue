<script setup lang="ts">
// The second factor: the six digits of the authenticator app, or a recovery code. It takes what people paste and
// type ("123 456", Arabic or Persian digits), so there is no length limit that would cut a paste short; send it
// through twoFactorAnswer() (utils/two-factor.ts), which cleans it up.
const model = defineModel<string>({ default: '' })

withDefaults(defineProps<{ recovery?: boolean; required?: boolean; error?: string | null }>(), { recovery: false, required: false, error: undefined })

const { t } = useI18n()
</script>

<template>
  <!-- The key gives each kind a field of its own, so a browser does not offer one for the other. -->
  <UiInput
    :key="recovery ? 'recovery' : 'app'"
    v-model="model"
    :label="recovery ? t('auth.two_factor.recovery_code') : t('auth.two_factor.code')"
    :name="recovery ? 'recovery_code' : 'code'"
    :autocomplete="recovery ? 'off' : 'one-time-code'"
    :inputmode="recovery ? 'text' : 'numeric'"
    dir="ltr"
    :required="required"
    :error="error"
  />
</template>
