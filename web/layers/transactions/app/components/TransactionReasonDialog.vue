<script setup lang="ts">
// Why something is cancelled: asked for, because it stays in the history with its reason.
// Not `UiConfirmDialog`: its way out is called Cancel, next to an action that is itself a cancelling.
const open = defineModel<boolean>('open', { default: false })
const reason = defineModel<string>('reason', { default: '' })
withDefaults(defineProps<{ title: string; message: string; confirmLabel?: string; pending?: boolean; error?: string | null; reasonError?: string }>(), { confirmLabel: undefined, pending: false, error: undefined, reasonError: undefined })
defineEmits<{ confirm: [] }>()

const { t } = useI18n()
</script>

<template>
  <UiDialog v-model:open="open" :title="title" :description="message" :locked="pending">
    <UiField v-slot="{ id, describedBy, invalid }" :label="t('transactions.void.reason')" :hint="t('transactions.void.reason_hint')" :error="reasonError" required>
      <textarea
        :id="id"
        v-model="reason"
        name="reason"
        rows="3"
        dir="auto"
        required
        :maxlength="500"
        :aria-describedby="describedBy"
        :aria-invalid="invalid || undefined"
        class="w-full rounded-button border bg-ground px-4 py-3 text-body text-ink"
        :class="invalid ? 'border-danger' : 'border-muted/70'"
      />
    </UiField>
    <UiNotice v-if="error" kind="danger">{{ error }}</UiNotice>
    <template #actions>
      <UiButton variant="secondary" size="sm" :disabled="pending" data-testid="cancel" @click="open = false">{{ t('transactions.void.back') }}</UiButton>
      <UiButton variant="danger" size="sm" :loading="pending" data-testid="confirm" @click="$emit('confirm')">{{ confirmLabel ?? t('transactions.actions.void') }}</UiButton>
    </template>
  </UiDialog>
</template>
