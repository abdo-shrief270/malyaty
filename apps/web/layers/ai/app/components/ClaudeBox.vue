<script setup lang="ts">
// The round box to write to Claude in, with its send button. Enter sends, Shift and Enter begins a new line. It grows with
// the text. While `pending` the text can be written but not sent. The parent empties `v-model` once the text has arrived.
//
// Where the browser can turn speech into text there is a microphone: the words come into the box, to be read and sent like
// typed ones. With `photos` a picture can go along (`v-model:photo`), with or without words; it is made smaller first.
const model = defineModel<string>({ default: '' })
const photo = defineModel<File | null>('photo', { default: null })

const props = withDefaults(defineProps<{ placeholder: string; label?: string; maxlength?: number; photos?: boolean; pending?: boolean; disabled?: boolean }>(), {
  label: undefined,
  maxlength: 2000,
  photos: false,
  pending: false,
  disabled: false,
})
const emit = defineEmits<{ send: [text: string, photo: File | null] }>()

const { t } = useI18n()
const field = useTemplateRef<HTMLTextAreaElement>('field')

// --- a photo ------------------------------------------------------------------------------------------------------------
const chooser = useTemplateRef<HTMLInputElement>('chooser')
const isReading = ref(false)
const isUnreadable = ref(false)
const preview = useObjectUrl(photo)
// Of several, only the one chosen last counts.
let choices = 0

async function take(file: File | undefined): Promise<void> {
  if (!file) return
  const choice = ++choices
  isReading.value = true
  isUnreadable.value = false
  try {
    const small = await shrinkPhoto(file)
    if (choice === choices) photo.value = small
  } catch {
    if (choice === choices) isUnreadable.value = true
  } finally {
    if (choice === choices) isReading.value = false
  }
}
function onChosen(): void {
  void take(chooser.value?.files?.[0])
  // So that the same one can be chosen again.
  if (chooser.value) chooser.value.value = ''
}
function removePhoto(): void {
  choices += 1
  isReading.value = false
  photo.value = null
  field.value?.focus()
}
/** Pasted or dropped on a computer. Some programs copy a text together with a picture of it: then the text is meant. */
function onTransfer(event: Event, data: DataTransfer | null): void {
  if (!props.photos || !data?.files.length || data.getData('text/plain')) return
  event.preventDefault()
  void take(data.files[0])
}

// --- speaking -----------------------------------------------------------------------------------------------------------
let before = ''
const voice = useDictation((words) => (model.value = `${before}${words}`.slice(0, props.maxlength)))
function speak(): void {
  before = model.value.trim() ? `${model.value.trimEnd()} ` : ''
  voice.toggle()
}
function onTyped(): void {
  // The hand corrects what was heard: more words would write over it.
  voice.cancel()
}

// --- sending ------------------------------------------------------------------------------------------------------------
const canSend = computed(() => (!!model.value.trim() || !!photo.value) && !isReading.value && !props.pending && !props.disabled)

function send(): void {
  if (!canSend.value) return field.value?.focus()
  voice.cancel()
  isUnreadable.value = false
  emit('send', model.value.trim(), photo.value)
}
function onKeydown(event: KeyboardEvent): void {
  // While a keyboard composes a word, Enter chooses it.
  if (event.key !== 'Enter' || event.shiftKey || event.isComposing) return
  event.preventDefault()
  send()
}

defineExpose({ focus: () => field.value?.focus() })

const tool = 'inline-flex size-11 shrink-0 items-center justify-center rounded-full transition-colors disabled:cursor-not-allowed disabled:opacity-60'
</script>

<template>
  <div class="flex flex-col gap-2">
    <form
      class="flex min-h-[52px] flex-col rounded-[26px] bg-surface p-1 has-[textarea:focus-visible]:outline-2 has-[textarea:focus-visible]:outline-offset-2 has-[textarea:focus-visible]:outline-primary"
      data-testid="claude-box"
      @submit.prevent="send"
      @paste="onTransfer($event, $event.clipboardData)"
      @dragover="photos && $event.preventDefault()"
      @drop="onTransfer($event, $event.dataTransfer)"
    >
      <div v-if="preview || isReading" class="flex items-center gap-2 px-3 pt-2">
        <img v-if="preview && !isReading" :src="preview" :alt="t('claude.photo.chosen')" class="size-16 rounded-tile object-cover" data-testid="claude-photo-preview" >
        <div v-else role="status" class="skeleton size-16 rounded-tile"><span class="sr-only">{{ t('states.loading') }}</span></div>
        <button type="button" :class="tool" class="text-muted hover:bg-line" :aria-label="t('claude.photo.remove')" :title="t('claude.photo.remove')" data-testid="claude-photo-remove" @click="removePhoto">
          <UiIcon name="x" :size="20" />
        </button>
      </div>
      <div class="flex min-h-11 items-end ps-4">
        <textarea
          ref="field"
          v-model="model"
          rows="1"
          :dir="model ? 'auto' : undefined"
          :maxlength="maxlength"
          :placeholder="photo ? t('claude.photo.words') : placeholder"
          :aria-label="label ?? placeholder"
          :disabled="disabled"
          enterkeyhint="send"
          class="field-sizing-content max-h-40 min-w-0 flex-1 resize-none self-center bg-transparent py-2 pe-1 text-body text-ink outline-none"
          data-testid="claude-text"
          @input="onTyped"
          @keydown="onKeydown"
        />
        <template v-if="photos">
          <input ref="chooser" type="file" accept="image/*" class="hidden" data-testid="claude-photo-input" @change="onChosen" >
          <button type="button" :class="tool" class="text-muted hover:bg-line" :aria-label="t('claude.photo.add')" :title="t('claude.photo.add')" :disabled="disabled" data-testid="claude-photo" @click="chooser?.click()">
            <UiIcon name="camera" :size="20" />
          </button>
        </template>
        <button
          v-if="voice.isSupported"
          type="button"
          :class="[tool, voice.isListening.value ? 'bg-primary-soft text-primary-strong' : 'text-muted hover:bg-line']"
          :aria-label="t(voice.isListening.value ? 'claude.voice.stop' : 'claude.voice.start')"
          :title="t(voice.isListening.value ? 'claude.voice.stop' : 'claude.voice.start')"
          :disabled="disabled"
          data-testid="claude-voice"
          @click="speak"
        >
          <UiIcon :name="voice.isListening.value ? 'square' : 'mic'" :size="20" />
        </button>
        <button
          type="submit"
          :class="tool"
          class="ms-1 bg-primary text-white hover:bg-primary-strong"
          :aria-label="t('claude.send')"
          :title="t('claude.send')"
          :disabled="pending || disabled"
          data-testid="claude-send"
        >
          <UiIcon name="arrow-up" :size="20" />
        </button>
      </div>
    </form>

    <UiNotice v-if="isUnreadable" kind="attention" data-testid="claude-photo-error">{{ t('claude.photo.unreadable') }}</UiNotice>
    <UiNotice v-if="voice.isTelling.value" data-testid="claude-voice-note">
      {{ t('claude.voice.note') }}
      <template #action>
        <UiButton size="sm" icon="mic" data-testid="claude-voice-agree" @click="voice.agree">{{ t('claude.voice.agree') }}</UiButton>
        <UiButton size="sm" variant="secondary" @click="voice.cancel">{{ t('claude.voice.not_now') }}</UiButton>
      </template>
    </UiNotice>
    <ClaudeThinking v-else-if="voice.isListening.value" :text="t('claude.voice.listening')" class="justify-center" data-testid="claude-listening" />
    <UiNotice v-else-if="voice.problem.value" kind="attention" data-testid="claude-voice-problem">{{ t(`claude.voice.${voice.problem.value}`) }}</UiNotice>
  </div>
</template>
