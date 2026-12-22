<script setup lang="ts">
// "Are you sure?" for an action that takes something away: a title, one sentence, Cancel and the action by name.
// The parent runs the action on `confirm` and closes the dialog when it went through; a failure shows in `error`.
// While it runs (`pending`) the dialog cannot be closed: that would not stop the action, only hide how it ended.
const open = defineModel<boolean>('open', { default: false })

withDefaults(
  defineProps<{ title: string; message?: string; confirmLabel: string; danger?: boolean; pending?: boolean; error?: string | null; confirmDisabled?: boolean }>(),
  { message: undefined, danger: false, pending: false, error: undefined, confirmDisabled: false },
)

defineEmits<{ confirm: [] }>()

const { t } = useI18n()
</script>

<template>
  <UiDialog v-model:open="open" :title="title" :description="message" :locked="pending">
    <slot />
    <UiNotice v-if="error" kind="danger">{{ error }}</UiNotice>
    <template #actions>
      <UiButton variant="secondary" size="sm" :disabled="pending" data-testid="cancel" @click="open = false">{{ t('common.cancel') }}</UiButton>
      <UiButton :variant="danger ? 'danger' : 'primary'" size="sm" :loading="pending" :disabled="confirmDisabled" data-testid="confirm" @click="$emit('confirm')">
        {{ confirmLabel }}
      </UiButton>
    </template>
  </UiDialog>
</template>
