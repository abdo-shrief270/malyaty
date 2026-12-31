<script setup lang="ts">
// The round box to write to Claude in, with its send button. Enter sends, Shift and Enter begins a new line. It grows with
// the text. While `pending` the text can be written but not sent. The parent empties `v-model` once the text has arrived.
const model = defineModel<string>({ default: '' })

const props = withDefaults(defineProps<{ placeholder: string; label?: string; maxlength?: number; pending?: boolean; disabled?: boolean }>(), {
  label: undefined,
  maxlength: 2000,
  pending: false,
  disabled: false,
})
const emit = defineEmits<{ send: [text: string] }>()

const { t } = useI18n()
const field = useTemplateRef<HTMLTextAreaElement>('field')
const canSend = computed(() => !!model.value.trim() && !props.pending && !props.disabled)

function send(): void {
  if (canSend.value) emit('send', model.value.trim())
  else field.value?.focus()
}
function onKeydown(event: KeyboardEvent): void {
  // While a keyboard composes a word, Enter chooses it.
  if (event.key !== 'Enter' || event.shiftKey || event.isComposing) return
  event.preventDefault()
  send()
}

defineExpose({ focus: () => field.value?.focus() })
</script>

<template>
  <form
    class="flex min-h-[52px] items-end gap-2 rounded-[26px] bg-surface p-1 ps-5 has-[textarea:focus-visible]:outline-2 has-[textarea:focus-visible]:outline-offset-2 has-[textarea:focus-visible]:outline-primary"
    data-testid="claude-box"
    @submit.prevent="send"
  >
    <textarea
      ref="field"
      v-model="model"
      rows="1"
      :dir="model ? 'auto' : undefined"
      :maxlength="maxlength"
      :placeholder="placeholder"
      :aria-label="label ?? placeholder"
      :disabled="disabled"
      enterkeyhint="send"
      class="field-sizing-content max-h-40 min-w-0 flex-1 resize-none self-center bg-transparent py-2 text-body text-ink outline-none"
      data-testid="claude-text"
      @keydown="onKeydown"
    />
    <button
      type="submit"
      class="inline-flex size-11 shrink-0 items-center justify-center rounded-full bg-primary text-white transition-colors hover:bg-primary-strong disabled:cursor-not-allowed disabled:opacity-60"
      :aria-label="t('claude.send')"
      :title="t('claude.send')"
      :disabled="pending || disabled"
      data-testid="claude-send"
    >
      <UiIcon name="arrow-up" :size="20" />
    </button>
  </form>
</template>
