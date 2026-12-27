<script setup lang="ts">
import type { ArrangedWidget } from '../utils/home-arrangement'

// The order of the home page, for the member alone: up, down, show and hide, saved together. Widgets this app cannot draw
// are not in the list and stay as they are. "Standard order" is the API's to say, so it is saved at once and then shown.
//
//   <ArrangeHomeDialog v-model:open="arranging" />
const open = defineModel<boolean>('open', { default: false })

const { t, te } = useI18n()
const toasts = useToasts()
const describe = useApiErrorMessage()
const stillHere = useStillHere()
const arrangement = useHomeArrangement()

const list = ref<HTMLElement | null>(null)
const widgets = shallowRef<ArrangedWidget[]>([])
const start = shallowRef<ArrangedWidget[]>([])
const saving = ref<'save' | 'standard' | null>(null)
const failure = ref<{ kind: 'danger' | 'attention'; text: string } | null>(null)
/** What a move did, for who does not see it. */
const spoken = ref('')

const prefs = useLoad(arrangement.read, { immediate: false })
function take(): void {
  if (!prefs.data.value) return
  start.value = widgets.value = arrangement.widgetsOf(prefs.data.value)
}
async function load(): Promise<void> {
  await prefs.reload()
  take()
}
watch(open, (isOpen) => {
  if (!isOpen) return
  failure.value = null
  spoken.value = ''
  widgets.value = start.value = []
  void load()
}, { immediate: true })

/** A widget is named by the message `dashboard.widgets.<key>` of its layer. */
const nameOf = (key: string): string => (te(`dashboard.widgets.${key}`) ? t(`dashboard.widgets.${key}`) : t('dashboard.arrange.other'))

const isChanged = computed(() => JSON.stringify(widgets.value) !== JSON.stringify(start.value))
const isDirty = computed(() => open.value && isChanged.value)
const guard = useUnsavedGuard(() => isDirty.value)
const close = (): Promise<void> => guard.attempt(() => (open.value = false))

async function move(key: string, step: -1 | 1): Promise<void> {
  const moved = movedWidget(widgets.value, key, step)
  if (!moved) return
  widgets.value = moved
  spoken.value = t('dashboard.arrange.moved', { name: nameOf(key), position: moved.findIndex((widget) => widget.key === key) + 1, total: moved.length })
  await nextTick()
  // The row went elsewhere, and at the end its button is off: go on with the other one.
  const buttons = [step, -step].map((side) => list.value?.querySelector<HTMLButtonElement>(`[data-arrange="${key}"] [data-move="${side}"]`))
  buttons.find((button) => button && !button.disabled)?.focus()
}

function toggle(key: string): void {
  widgets.value = widgets.value.map((widget) => (widget.key === key ? { ...widget, hidden: !widget.hidden } : widget))
  spoken.value = t(`dashboard.arrange.now_${widgets.value.find((widget) => widget.key === key)?.hidden ? 'hidden' : 'shown'}`, { name: nameOf(key) })
}

async function send(what: 'save' | 'standard'): Promise<void> {
  if (saving.value) return
  saving.value = what
  failure.value = null
  let back = `[data-testid="arrange-${what}"]`
  try {
    if (what === 'save') await arrangement.save(widgets.value)
    else await arrangement.standard()
    if (!stillHere()) return
    if (what === 'save') {
      start.value = widgets.value
      open.value = false
      back = '[data-testid="arrange-home"]'
      toasts.success(t('dashboard.arrange.done'))
    } else {
      // What was chosen to be shown or hidden meanwhile stays, to be saved.
      const wanted = new Map(widgets.value.map((widget) => [widget.key, widget.hidden]))
      await load()
      if (!stillHere()) return
      widgets.value = widgets.value.map((widget) => ({ ...widget, hidden: wanted.get(widget.key) ?? widget.hidden }))
      spoken.value = t('dashboard.arrange.standard_done')
    }
  } catch (cause) {
    if (!stillHere()) return
    failure.value = isAnswerLost(cause) ? { kind: 'attention', text: t('dashboard.arrange.unsure') } : { kind: 'danger', text: t('dashboard.arrange.failed', { reason: describe(cause) }) }
  } finally {
    saving.value = null
  }
  // The button was off meanwhile.
  await keepFocus(back)
}
</script>

<template>
  <div class="contents">
    <UiDialog
      v-model:open="open"
      :title="t('dashboard.arrange.title')"
      :description="t('dashboard.arrange.text')"
      :locked="!!saving || isDirty"
      data-testid="arrange-dialog"
      @cancel.self="isDirty && !saving && close()"
      @click.self="isDirty && !saving && close()"
    >
      <UiNotice v-if="failure" :kind="failure.kind" data-testid="arrange-failure">{{ failure.text }}</UiNotice>
      <!-- Not on the page while closed: its empty state would be a second one there. -->
      <UiAsync v-if="open" :pending="prefs.pending.value && !widgets.length" :error="prefs.error.value" :empty="!widgets.length" :empty-message="t('dashboard.arrange.empty')" @retry="load">
        <ol ref="list" class="divide-y divide-line">
          <li v-for="(widget, index) in widgets" :key="widget.key" class="flex min-h-14 flex-wrap items-center gap-x-3 gap-y-1 py-2" :data-arrange="widget.key">
            <p class="min-w-32 flex-1 break-words text-body font-semibold" :class="widget.hidden ? 'text-muted' : 'text-ink'">
              {{ nameOf(widget.key) }}
              <UiStatus v-if="widget.hidden" class="block">{{ t('dashboard.arrange.hidden') }}</UiStatus>
            </p>
            <div class="flex items-center gap-2">
              <UiButton variant="secondary" size="sm" icon="arrow-up" :disabled="!index || !!saving" :aria-label="t('dashboard.arrange.up_of', { name: nameOf(widget.key) })" data-move="-1" @click="move(widget.key, -1)"><span class="max-sm:sr-only">{{ t('dashboard.arrange.up') }}</span></UiButton>
              <UiButton variant="secondary" size="sm" icon="arrow-down" :disabled="index === widgets.length - 1 || !!saving" :aria-label="t('dashboard.arrange.down_of', { name: nameOf(widget.key) })" data-move="1" @click="move(widget.key, 1)"><span class="max-sm:sr-only">{{ t('dashboard.arrange.down') }}</span></UiButton>
              <UiButton variant="secondary" size="sm" class="min-w-20" :disabled="!!saving" :aria-label="t(`dashboard.arrange.${widget.hidden ? 'show' : 'hide'}_of`, { name: nameOf(widget.key) })" data-toggle @click="toggle(widget.key)">{{ t(`dashboard.arrange.${widget.hidden ? 'show' : 'hide'}`) }}</UiButton>
            </div>
          </li>
        </ol>
        <UiButton variant="link" class="self-start" :loading="saving === 'standard'" :disabled="!!saving" data-testid="arrange-standard" @click="send('standard')">{{ t('dashboard.arrange.standard') }}</UiButton>
      </UiAsync>
      <p class="sr-only" role="status" data-testid="arrange-spoken">{{ spoken }}</p>
      <template #actions>
        <UiButton variant="secondary" size="sm" :disabled="!!saving" data-testid="arrange-cancel" @click="close">{{ t('common.cancel') }}</UiButton>
        <UiButton v-if="widgets.length" size="sm" :loading="saving === 'save'" :disabled="!isChanged || !!saving" data-testid="arrange-save" @click="send('save')">{{ t('common.save') }}</UiButton>
      </template>
    </UiDialog>
    <UnsavedQuestion :guard="guard" :message="t('dashboard.arrange.unsaved')" :stay="t('dashboard.arrange.stay')" />
  </div>
</template>
