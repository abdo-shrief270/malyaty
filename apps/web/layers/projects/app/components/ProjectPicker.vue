<script setup lang="ts">
import { X } from '@lucide/vue'
import type { ApiPage } from '~/types/api'
import type { Project, ProjectSummary } from '../types/projects'

// A field to choose one project, for the forms of other layers. The value holds `{ id, name }`, as records carry their
// project, or null; send the id. `choose` gives the whole project of a choice made here (its client, its rate).
//
//   <ProjectPicker v-model="project" :label="t('time.form.project')" required :error="form.fieldError('project_id')" />
//
//   contact    offers only the projects of this client
//   required   no way to leave it empty; without it the field has a clear button
//   label, hint, error, disabled   as on <UiInput>
//
// Typing searches the API by the name of the project and of its client. Work that is over is offered last: there can be
// something left to add to it. Cancelled ones are left out, except the one the record has already.
const model = defineModel<ProjectSummary | null>({ default: null })

const props = withDefaults(defineProps<{ label: string; contact?: string | null; hint?: string; error?: string | null; required?: boolean; disabled?: boolean }>(), {
  contact: null,
  hint: undefined,
  error: undefined,
  required: false,
  disabled: false,
})
const emit = defineEmits<{ choose: [project: Project | null] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const describe = useApiErrorMessage()
const canView = computed(() => can('projects.view'))
const isOff = computed(() => props.disabled || !canView.value)

const field = ref<HTMLElement | null>(null)
const input = ref<HTMLInputElement | null>(null)
const popup = ref<HTMLElement | null>(null)

/** What is being typed; null while the field shows the choice. */
const typed = ref<string | null>(null)
const text = computed(() => typed.value ?? model.value?.name ?? '')
const query = computed(() => (typed.value ?? '').trim())

const found = shallowRef<Project[]>([])
/** What `found` answers; null until the first answer, and after a failure. */
const answered = ref<string | null>(null)
const more = ref(false)
const failure = ref<string | null>(null)
const isSearching = computed(() => answered.value !== query.value && !failure.value)
let latest = 0
let timer: number | undefined

async function search(): Promise<void> {
  window.clearTimeout(timer)
  const call = ++latest
  const wanted = query.value
  failure.value = null
  try {
    const page = await api.get<ApiPage<Project>>('/projects', { query: { limit: 50, filter: { status: 'lead,active,paused,done', contact_id: props.contact || undefined, search: wanted || undefined } } })
    if (call !== latest) return
    found.value = [...page.data].sort((a, b) => Number(a.status === 'done') - Number(b.status === 'done'))
    more.value = page.meta.next_cursor !== null
    answered.value = wanted
  } catch (cause) {
    if (call !== latest) return
    found.value = []
    answered.value = null
    failure.value = describe(cause)
  }
}

/** An answer that is on its way is for nobody any more. */
function drop(): void {
  window.clearTimeout(timer)
  latest += 1
  answered.value = null
}
watch([query, () => props.contact], () => {
  drop()
  failure.value = null
  if (box.open.value) timer = window.setTimeout(() => void search(), 250)
})
onBeforeUnmount(drop)

const options = computed<Project[]>(() => (isSearching.value || failure.value ? [] : found.value))

function set(project: Project | null): void {
  if (project?.id === model.value?.id) return
  model.value = project && { id: project.id, name: project.name }
  emit('choose', project)
}

const box = useCombobox(field, popup, {
  count: () => options.value.length,
  start: () => {
    if (!query.value) return options.value.findIndex((option) => option.id === model.value?.id)
    const exact = options.value.findIndex((option) => nameKey(option.name) === nameKey(query.value))
    return exact === -1 && options.value.length ? 0 : exact
  },
  choose: (index) => {
    const option = options.value[index]
    if (!option) return
    set(option)
    typed.value = null
  },
})
watch(options, () => {
  if (box.open.value) box.restart()
})
watch(box.open, (isOpen) => {
  if (!isOpen) drop()
})

function show(): void {
  if (isOff.value || (box.open.value && !failure.value)) return
  box.show()
  void search()
}
function onClick(): void {
  if (!box.open.value) input.value?.select()
  show()
}
function onInput(event: Event): void {
  const before = query.value
  typed.value = (event.target as HTMLInputElement).value
  if (box.open.value) return
  box.show()
  // Another text is searched for by itself.
  if (query.value === before) void search()
}
function onKeydown(event: KeyboardEvent): void {
  if (['ArrowDown', 'ArrowUp'].includes(event.key) && !box.open.value && !event.isComposing) {
    event.preventDefault()
    show()
    return
  }
  box.onKeydown(event)
}
function onBlur(): void {
  // Emptied on purpose, and left: no project.
  if (typed.value !== null && query.value === '' && !props.required) set(null)
  typed.value = null
  box.hide()
}
function clear(): void {
  set(null)
  typed.value = null
  input.value?.focus()
}
</script>

<template>
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="hint" :error="error" :required="required">
    <div ref="field" class="relative">
      <input
        :id="id"
        ref="input"
        type="text"
        role="combobox"
        autocomplete="off"
        spellcheck="false"
        aria-autocomplete="list"
        aria-haspopup="listbox"
        :maxlength="100"
        :aria-expanded="box.open.value"
        :aria-controls="box.open.value ? box.listId : undefined"
        :aria-activedescendant="box.activeId.value"
        :aria-describedby="describedBy"
        :aria-invalid="invalid || undefined"
        :aria-required="required || undefined"
        :disabled="isOff"
        :placeholder="t('projects.picker.placeholder')"
        :value="text"
        class="min-h-11 w-full rounded-field border bg-ground ps-4 pe-12 text-start text-body text-ellipsis text-ink disabled:bg-surface disabled:text-muted"
        :class="invalid ? 'border-danger' : 'border-muted/70'"
        data-testid="project-picker"
        @click="onClick"
        @input="onInput"
        @keydown="onKeydown"
        @blur="onBlur"
      >
      <button
        v-if="model && !required && !isOff"
        type="button"
        class="absolute end-0.5 top-1/2 inline-flex size-11 -translate-y-1/2 items-center justify-center rounded-full text-muted hover:text-ink"
        :aria-label="t('projects.picker.clear')"
        :title="t('projects.picker.clear')"
        data-testid="project-clear"
        @click="clear"
      >
        <UiIcon :icon="X" :size="20" />
      </button>
      <UiIcon v-else name="chevron-down" :size="20" class="pointer-events-none absolute end-3.5 top-1/2 -translate-y-1/2 text-muted" />

      <div
        v-if="box.open.value"
        ref="popup"
        popover="manual"
        class="fixed inset-auto z-50 m-0 overflow-y-auto rounded-field border border-line bg-ground p-1.5 text-ink"
        data-testid="project-options"
        @mousedown.prevent
      >
        <div v-if="failure" class="flex flex-col items-start gap-2 px-3 py-2.5">
          <p role="alert" class="text-body text-ink">{{ failure }}</p>
          <UiButton variant="secondary" size="sm" @click="search">{{ t('states.retry') }}</UiButton>
        </div>
        <p v-else-if="isSearching" role="status" class="px-3 py-2.5 text-body text-muted">{{ t('states.loading') }}</p>
        <p v-else-if="!options.length" role="status" class="px-3 py-2.5 text-body text-muted">{{ query ? t('projects.picker.none_match', { query: isolate(query) }) : t('projects.picker.empty') }}</p>
        <ul v-show="options.length" :id="box.listId" role="listbox" :aria-label="label">
          <li
            v-for="(option, index) in options"
            :id="box.optionId(index)"
            :key="option.id"
            role="option"
            :aria-selected="option.id === model?.id"
            class="flex min-h-11 cursor-pointer items-center gap-2 rounded-nav px-3 py-1.5 text-body"
            :class="index === box.active.value ? 'bg-primary-soft text-primary-strong' : 'text-ink'"
            :data-option="option.id"
            @mousemove="box.active.value = index"
            @click="box.choose(index)"
          >
            <span class="min-w-0 flex-1 break-words">
              <bdi>{{ option.name }}</bdi>
              <span class="block text-caption text-muted"><bdi>{{ option.contact.name }}</bdi></span>
            </span>
            <UiIcon v-if="option.id === model?.id" name="check" :size="20" />
          </li>
        </ul>
        <p v-if="more && !isSearching" class="px-3 py-2 text-caption text-muted">{{ t('projects.picker.more') }}</p>
      </div>
    </div>
  </UiField>
</template>
