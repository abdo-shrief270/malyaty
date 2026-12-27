<script setup lang="ts">
// Why something is cancelled: asked for, because it stays in the history with its reason.
const open = defineModel<boolean>('open', { default: false })
const reason = defineModel<string>('reason', { default: '' })
withDefaults(defineProps<{ title: string; message: string; confirmLabel?: string; pending?: boolean; error?: string | null; reasonError?: string }>(), { confirmLabel: undefined, pending: false, error: undefined, reasonError: undefined })
defineEmits<{ confirm: [] }>()

const { t } = useI18n()
</script>

<template>
  <UiConfirmDialog v-model:open="open" :title="title" :message="message" :confirm-label="confirmLabel ?? t('transactions.actions.void')" danger :pending="pending" :error="error" @confirm="$emit('confirm')">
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
  </UiConfirmDialog>
</template>
