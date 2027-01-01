<script setup lang="ts">
import type { AdminModule } from '#layers/admin/app/types/admin'
import type { Locale } from '~/types/api'

// Before a feature is stopped for everybody: what that does, and what people read meanwhile. For one that is stopped
// already it changes what they read. Both languages may stay empty: then people read the standard sentence.
const open = defineModel<boolean>('open', { default: false })
const props = withDefaults(defineProps<{ module: AdminModule | null; pending?: boolean; error?: string | null; fieldError: (name: string) => string | undefined }>(), { pending: false, error: undefined })
const emit = defineEmits<{ confirm: [message: Record<Locale, string | null>] }>()

const MAX = 200
const LANGUAGES: Locale[] = ['ar', 'en']

const { t } = useI18n()
const labels = useAdminLabels()

const standard = (locale: Locale): string => t(`admin.modules.standard.${locale}`)
const typed = reactive<Record<Locale, string>>({ ar: '', en: '' })
/** What was there when it opened. The standard sentence is an empty field, which says so. */
const before = ref<Record<Locale, string>>({ ar: '', en: '' })

watch(open, (value) => {
  if (!value) return
  const now = props.module?.pause?.message
  const own = (locale: Locale): string => (now && now[locale] !== standard(locale) ? now[locale] : '')
  before.value = { ar: own('ar'), en: own('en') }
  Object.assign(typed, before.value)
})

const isPaused = computed(() => !!props.module?.pause)
const isDirty = computed(() => open.value && LANGUAGES.some((locale) => typed[locale].trim() !== before.value[locale]))
const guard = useUnsavedGuard(() => isDirty.value && !props.pending)
const close = (): void => void guard.attempt(() => (open.value = false))

const name = computed(() => (props.module ? labels.moduleName(props.module.key) : ''))
function confirm(): void {
  emit('confirm', { ar: typed.ar.trim() || null, en: typed.en.trim() || null })
}
</script>

<template>
  <div class="contents">
    <UiDialog
      v-model:open="open"
      :title="t(isPaused ? 'admin.modules.words.title' : 'admin.modules.pause.title', { name })"
      :description="isPaused ? undefined : t('admin.modules.pause.text')"
      :locked="pending || isDirty"
      data-testid="pause-dialog"
      @cancel.self="isDirty && !pending && close()"
      @click.self="isDirty && !pending && close()"
    >
      <p v-if="!isPaused && module" class="text-body text-ink">{{ labels.plural('admin.modules.pause.workspaces', module.workspaces_enabled) }}</p>
      <p v-if="!isPaused && module?.required_by.length" class="text-body text-muted">{{ t('admin.modules.pause.needed_by', { modules: labels.moduleNames(module.required_by) }) }}</p>
      <form class="flex flex-col gap-4" novalidate @submit.prevent="confirm">
        <h3 v-if="!isPaused" class="text-row font-semibold text-ink">{{ t('admin.modules.pause.words') }}</h3>
        <AdminTextarea
          v-for="locale in LANGUAGES"
          :key="locale"
          v-model="typed[locale]"
          :name="`message-${locale}`"
          :rows="2"
          :maxlength="MAX"
          :dir="locale === 'ar' ? 'rtl' : 'ltr'"
          :lang="locale"
          :label="t(`admin.modules.words.${locale}`)"
          :hint="t('admin.modules.words.hint', { text: isolate(standard(locale)) })"
          :error="fieldError(`message.${locale}`)"
        />
      </form>
      <UiNotice v-if="error" kind="danger" data-testid="pause-error">{{ error }}</UiNotice>
      <template #actions>
        <UiButton variant="secondary" size="sm" :disabled="pending" data-testid="cancel" @click="close">{{ t('common.cancel') }}</UiButton>
        <UiButton :variant="isPaused ? 'primary' : 'danger'" size="sm" :loading="pending" data-testid="confirm" @click="confirm">{{ t(isPaused ? 'admin.modules.words.save' : 'admin.modules.pause.action') }}</UiButton>
      </template>
    </UiDialog>
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
