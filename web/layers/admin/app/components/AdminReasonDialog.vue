<script setup lang="ts">
// "Are you sure?" for a change that needs a reason, which is kept in the audit log: suspending a user, closing a
// workspace, signing in as a user. The title names who or what it is about.
const open = defineModel<boolean>('open', { default: false })

const props = withDefaults(
  defineProps<{ title: string; message?: string; confirmLabel: string; danger?: boolean; pending?: boolean; error?: string | null; reasonError?: string; min?: number; max?: number }>(),
  // The limits of `AdminReason` in admin.yaml; an impersonation brings its own.
  { message: undefined, danger: false, pending: false, error: undefined, reasonError: undefined, min: 3, max: 500 },
)

const emit = defineEmits<{ confirm: [reason: string] }>()

const { t } = useI18n()
const reason = ref('')
// Characters as the API counts them, not UTF-16 halves.
const length = computed(() => [...reason.value.trim()].length)
const valid = computed(() => length.value >= props.min && length.value <= props.max)

watch(open, (value) => {
  if (value) reason.value = ''
})

function confirm(): void {
  if (valid.value) emit('confirm', reason.value.trim())
}
</script>

<template>
  <UiConfirmDialog v-model:open="open" :title="title" :message="message" :confirm-label="confirmLabel" :danger="danger" :pending="pending" :error="error" :confirm-disabled="!valid" @confirm="confirm">
    <slot />
    <UiField v-slot="{ id, describedBy, invalid }" :label="t('admin.reason.label')" :hint="t('admin.reason.hint', { min, max })" :error="reasonError ?? (length > max ? t('admin.reason.too_long', { max }) : undefined)" required>
      <textarea
        :id="id"
        v-model="reason"
        name="reason"
        rows="3"
        dir="auto"
        required
        :aria-describedby="describedBy"
        :aria-invalid="invalid || undefined"
        class="w-full rounded-button border bg-ground px-4 py-3 text-body text-ink"
        :class="invalid ? 'border-danger' : 'border-muted/70'"
      />
    </UiField>
  </UiConfirmDialog>
</template>
