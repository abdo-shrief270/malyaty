<script setup lang="ts">
// Money of a private account that somebody owes: everybody who may see dues sees who, how much and what for, and nothing of
// the account. Nothing to say in a workspace of one.
defineProps<{ private: boolean }>()

const { t } = useI18n()
const isAlone = useIsAlone()
</script>

<template>
  <p v-if="$props.private && !isAlone" role="status" class="flex items-start gap-2 text-caption text-muted" data-testid="others-see">
    <UiIcon name="lock" :size="18" class="mt-0.5 shrink-0" />{{ t('people.others_see') }}
  </p>
</template>
